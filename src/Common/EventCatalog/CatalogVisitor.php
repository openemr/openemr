<?php

/**
 * Walks one file's syntax tree and records classes, dispatch() calls, and listener registrations
 *
 * Runs after NameResolver, so class names are fully qualified. Scopes are tracked
 * on a stack so a dispatch() call on a variable can be traced to the `new Foo()`
 * assigned to it earlier in the same function.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\EventCatalog;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;

final class CatalogVisitor extends NodeVisitorAbstract
{
    private const FILE_SCOPE = '(file scope)';

    /** @var list<ClassInfo> */
    public array $classes = [];

    /** @var list<DispatchSite> */
    public array $dispatches = [];

    /** @var list<ListenerSite> */
    public array $listeners = [];

    /** @var list<string> enclosing class names, innermost last */
    private array $classStack = [];

    /** @var list<string> enclosing function names, innermost last */
    private array $functionStack = [];

    /** @var array<string, string> current scope: variable name => class of the `new` last assigned to it */
    private array $variables = [];

    /** @var list<array<string, string>> the variable maps of the enclosing scopes, innermost last */
    private array $outerVariables = [];

    /**
     * @param string $file project-relative path of the file being walked
     */
    public function __construct(
        private readonly string $file,
        private readonly Standard $printer,
        private readonly NodeFinder $finder,
    ) {
    }

    /**
     * Push scopes, and record classes, calls, and subscriber maps as they are reached.
     */
    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassLike) {
            $this->classStack[] = $node->namespacedName?->toString() ?? ($node->name?->toString() ?? '{anonymous}');
            if ($node instanceof Stmt\Class_ && $node->name !== null) {
                $this->classes[] = $this->classInfo($node);
            }
        } elseif ($node instanceof Node\FunctionLike) {
            $this->enterFunction($node);
        } elseif ($node instanceof Expr\Assign) {
            $this->trackAssignment($node);
        } elseif ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            $this->recordCall($node);
        }
        return null;
    }

    /**
     * Pop the scope a class or function opened.
     */
    public function leaveNode(Node $node): null
    {
        if ($node instanceof Stmt\ClassLike) {
            array_pop($this->classStack);
        } elseif ($node instanceof Node\FunctionLike) {
            array_pop($this->functionStack);
            $this->variables = array_pop($this->outerVariables) ?? [];
        }
        return null;
    }

    /**
     * Open a function scope; typed parameters seed the variable map, and a
     * getSubscribedEvents() method is read for its event names.
     */
    private function enterFunction(Node\FunctionLike $node): void
    {
        $name = match (true) {
            $node instanceof Stmt\ClassMethod, $node instanceof Stmt\Function_ => $node->name->toString(),
            default => '{closure}',
        };
        $this->functionStack[] = $name;
        $variables = [];
        foreach ($node->getParams() as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name) && $param->type instanceof Node\Name) {
                $variables[$param->var->name] = $param->type->toString();
            }
        }
        $this->outerVariables[] = $this->variables;
        $this->variables = $variables;

        if ($node instanceof Stmt\ClassMethod && $name === 'getSubscribedEvents') {
            $this->recordSubscriberMap($node);
        }
    }

    /**
     * Remember `$var = new Foo(...)` so a later dispatch($var) resolves to Foo.
     */
    private function trackAssignment(Expr\Assign $node): void
    {
        if (
            $node->var instanceof Expr\Variable
            && is_string($node->var->name)
            && $node->expr instanceof Expr\New_
            && $node->expr->class instanceof Node\Name
        ) {
            $this->variables[$node->var->name] = $node->expr->class->toString();
        }
    }

    /**
     * Record dispatch() and addListener() calls.
     */
    private function recordCall(Expr\MethodCall|Expr\NullsafeMethodCall $node): void
    {
        if (!$node->name instanceof Node\Identifier) {
            return;
        }
        $args = array_values(array_filter($node->args, static fn($arg): bool => $arg instanceof Node\Arg));
        $method = $node->name->toString();
        if ($method === 'dispatch' && $args !== []) {
            $this->dispatches[] = new DispatchSite(
                $this->site($node),
                $this->classOf($args[0]->value),
                isset($args[1]) ? $this->nameRef($args[1]->value) : null,
                $this->printer->prettyPrintExpr($node->var),
            );
        } elseif ($method === 'addListener' && count($args) >= 2) {
            $this->listeners[] = new ListenerSite($this->site($node), $this->nameRef($args[0]->value));
        }
    }

    /**
     * Record the keys of the array a getSubscribedEvents() method returns.
     */
    private function recordSubscriberMap(Stmt\ClassMethod $method): void
    {
        /** @var list<Stmt\Return_> $returns */
        $returns = $this->finder->findInstanceOf($method->stmts ?? [], Stmt\Return_::class);
        foreach ($returns as $return) {
            if (!$return->expr instanceof Expr\Array_) {
                continue;
            }
            foreach ($return->expr->items as $item) {
                if ($item->key !== null) {
                    $this->listeners[] = new ListenerSite(
                        new CodeSite($this->file, $item->getStartLine(), $this->scope()),
                        $this->nameRef($item->key),
                    );
                }
            }
        }
    }

    /**
     * The class of the object passed to dispatch(), when the source makes it plain.
     */
    private function classOf(Expr $expr): ?string
    {
        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
            return $expr->class->toString();
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->variables[$expr->name] ?? null;
        }
        return null;
    }

    /**
     * Describe an event-name argument, keeping the class and constant when it is `Foo::BAR`.
     */
    private function nameRef(Expr $expr): EventNameRef
    {
        if (
            $expr instanceof Expr\ClassConstFetch
            && $expr->class instanceof Node\Name
            && $expr->name instanceof Node\Identifier
        ) {
            $class = $expr->class->toString();
            $constant = $expr->name->toString();
            return new EventNameRef($class . '::' . $constant, $class, $constant);
        }
        return new EventNameRef($this->printer->prettyPrintExpr($expr));
    }

    /**
     * The current file, the node's line, and the enclosing scope.
     */
    private function site(Node $node): CodeSite
    {
        return new CodeSite($this->file, $node->getStartLine(), $this->scope());
    }

    /**
     * `Class::method`, `function()`, or `(file scope)` for the innermost enclosing scope.
     */
    private function scope(): string
    {
        $class = $this->classStack === [] ? null : $this->classStack[array_key_last($this->classStack)];
        $function = $this->functionStack === [] ? null : $this->functionStack[array_key_last($this->functionStack)];
        if ($class !== null) {
            return $class . '::' . ($function ?? '?');
        }
        return $function !== null ? $function . '()' : self::FILE_SCOPE;
    }

    /**
     * Collect a class's constants, public methods, and public properties.
     */
    private function classInfo(Stmt\Class_ $node): ClassInfo
    {
        $constants = [];
        foreach ($node->getConstants() as $group) {
            foreach ($group->consts as $const) {
                $constants[$const->name->toString()] = $const->value instanceof Node\Scalar\String_
                    ? $const->value->value
                    : $this->printer->prettyPrintExpr($const->value);
            }
        }

        $methods = [];
        $properties = [];
        foreach ($node->getMethods() as $method) {
            if (!$method->isPublic()) {
                continue;
            }
            $params = [];
            foreach ($method->params as $param) {
                $params[] = $this->paramText($param);
                if ($method->name->toString() === '__construct' && $param->isPublic() && $param->isPromoted()) {
                    $properties[] = $this->typedName($param->type, $param->var);
                }
            }
            $return = $method->returnType === null ? '' : ': ' . $this->typeText($method->returnType);
            $methods[] = new EventMethod(
                $method->name->toString(),
                $method->name->toString() . '(' . implode(', ', $params) . ')' . $return,
                self::docSummary($method->getDocComment()),
                $method->isStatic(),
            );
        }
        foreach ($node->getProperties() as $property) {
            if (!$property->isPublic()) {
                continue;
            }
            foreach ($property->props as $prop) {
                $properties[] = trim($this->typeText($property->type) . ' $' . $prop->name->toString());
            }
        }

        return new ClassInfo(
            $node->namespacedName?->toString() ?? ($node->name?->toString() ?? ''),
            new CodeSite($this->file, $node->getStartLine(), self::FILE_SCOPE),
            $node->extends?->toString(),
            $node->isAbstract(),
            $node->isFinal(),
            self::docSummary($node->getDocComment()),
            $constants,
            $methods,
            $properties,
        );
    }

    /**
     * A parameter as source text: `Type $name = default`.
     */
    private function paramText(Node\Param $param): string
    {
        $text = $this->typedName($param->type, $param->var, $param->variadic);
        if ($param->default !== null) {
            $text .= ' = ' . $this->printer->prettyPrintExpr($param->default);
        }
        return $text;
    }

    /**
     * `Type $name` for a parameter or promoted property.
     */
    private function typedName(Node\Identifier|Node\Name|Node\ComplexType|null $type, Expr\Variable|Expr\Error $var, bool $variadic = false): string
    {
        $name = $var instanceof Expr\Variable && is_string($var->name) ? $var->name : '?';
        return trim($this->typeText($type) . ' ' . ($variadic ? '...' : '') . '$' . $name);
    }

    /**
     * A type declaration as source text, or '' when there is none.
     */
    private function typeText(Node\Identifier|Node\Name|Node\ComplexType|null $type): string
    {
        return $type === null ? '' : $this->printer->prettyPrint([$type]);
    }

    /**
     * The first paragraph of a docblock, stopping at the first tag.
     */
    public static function docSummary(?Doc $doc): string
    {
        if ($doc === null) {
            return '';
        }
        $lines = [];
        foreach (preg_split('/\R/', $doc->getText()) ?: [] as $raw) {
            $line = trim(preg_replace('#^\s*(/\*\*|\*/|\*)#', '', $raw) ?? '');
            $line = trim(preg_replace('#\*/$#', '', $line) ?? '');
            if (str_starts_with($line, '@')) {
                break;
            }
            if ($line === '') {
                if ($lines !== []) {
                    break;
                }
                continue;
            }
            $lines[] = $line;
        }
        return implode(' ', $lines);
    }
}
