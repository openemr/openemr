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

namespace OpenEMR\EventCatalog;

use OpenEMR\Events\FailOpenEventDispatch;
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

    /**
     * Static helpers that dispatch for their caller: class => [method, event argument
     * position, event-name argument position]. A call to one counts as a dispatch at
     * the call, and the helper's own dispatch() call, which only forwards, is skipped.
     */
    private const DISPATCH_WRAPPERS = [
        FailOpenEventDispatch::class => ['dispatch', 2, 3],
    ];

    /** @var list<ClassInfo> */
    public array $classes = [];

    /** @var list<DispatchSite> */
    public array $dispatches = [];

    /** @var list<ListenerSite> */
    public array $listeners = [];

    /** @var list<string> enclosing class names, innermost last */
    private array $classStack = [];

    /** @var list<?string> the class each enclosing class extends, innermost last */
    private array $parentStack = [];

    /** @var list<string> enclosing function names, innermost last */
    private array $functionStack = [];

    /**
     * Current scope: variable name => [class, exact]. The class comes from the `new` last
     * assigned to it (exact), or from a parameter or catch type (a bound a subclass can meet).
     *
     * @var array<string, array{string, bool}>
     */
    private array $variables = [];

    /** @var list<array<string, array{string, bool}>> the variable maps of the enclosing scopes, innermost last */
    private array $outerVariables = [];

    /** @var array<int, Stmt\Foreach_> foreach loops by the object id of their iterable, until it has been visited */
    private array $pendingLoops = [];

    /** @var list<array<string, array{string, bool}>> the variable map on entering each enclosing branch, innermost last */
    private array $branchEntries = [];

    /**
     * For an `if` with an elseif or else: what the branches already left behind agree on,
     * keyed by the `if`'s index in $branchEntries.
     *
     * @var array<int, array<string, array{string, bool}>>
     */
    private array $ifPaths = [];

    /**
     * The condition of each `if` and `elseif` not yet visited, by object id, with the
     * $branchEntries indexes whose saved map becomes the state after the condition: it
     * always runs before the branches that follow it.
     *
     * @var array<int, array{Expr, list<int>}>
     */
    private array $pendingConditions = [];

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
        if (self::isBranch($node)) {
            $this->enterBranch($node);
        }
        if ($node instanceof Stmt\ClassLike) {
            $this->classStack[] = $node->namespacedName?->toString() ?? ($node->name?->toString() ?? '{anonymous}');
            $this->parentStack[] = $node instanceof Stmt\Class_ ? $node->extends?->toString() : null;
            if (
                ($node instanceof Stmt\Class_ || $node instanceof Stmt\Interface_ || $node instanceof Stmt\Trait_)
                && $node->name !== null
            ) {
                $this->classes[] = $this->classInfo($node);
            }
        } elseif ($node instanceof Node\FunctionLike) {
            $this->enterFunction($node);
        } elseif ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            $this->recordCall($node);
        } elseif ($node instanceof Expr\StaticCall) {
            $this->recordWrapperCall($node);
        } elseif ($node instanceof Stmt\Foreach_) {
            // The loop variables are bound after the iterable is evaluated; see leaveNode().
            $this->pendingLoops[spl_object_id($node->expr)] = $node;
        } elseif ($node instanceof Stmt\Catch_ && $node->var !== null && is_string($node->var->name)) {
            $types = array_map(static fn(Node\Name $type): string => $type->toString(), $node->types);
            if (count($types) === 1) {
                $this->variables[$node->var->name] = [$types[0], false];
            } else {
                unset($this->variables[$node->var->name]);
            }
        }
        return null;
    }

    /**
     * Pop the scope a class or function opened, and track an assignment once its
     * value has been visited, so `$e = $dispatcher->dispatch($e)` still sees `$e`.
     */
    public function leaveNode(Node $node): null
    {
        $loop = $this->pendingLoops[spl_object_id($node)] ?? null;
        if ($loop !== null && $loop->expr === $node) {
            unset($this->pendingLoops[spl_object_id($node)]);
            $this->forget($loop->valueVar);
            if ($loop->keyVar !== null) {
                $this->forget($loop->keyVar);
            }
        }
        if ($node instanceof Expr\Assign) {
            $this->trackAssignment($node);
        } elseif ($node instanceof Expr\AssignRef || $node instanceof Expr\AssignOp) {
            // `$e ??= new Foo()` may or may not replace $e, and `$e .= 'x'` makes it a string.
            $this->forget($node->var);
        } elseif ($node instanceof Stmt\Unset_) {
            foreach ($node->vars as $var) {
                $this->forget($var);
            }
        } elseif ($node instanceof Stmt\ClassLike) {
            array_pop($this->classStack);
            array_pop($this->parentStack);
        } elseif ($node instanceof Node\FunctionLike) {
            array_pop($this->functionStack);
            $this->variables = array_pop($this->outerVariables) ?? [];
        }
        if (self::isBranch($node)) {
            // Code after a branch can't tell whether it ran, so keep only what holds either way.
            $index = array_key_last($this->branchEntries);
            $this->variables = self::merge(array_pop($this->branchEntries) ?? [], $this->variables);
            if ($index !== null && isset($this->ifPaths[$index])) {
                $this->variables = self::merge($this->ifPaths[$index], $this->variables);
                unset($this->ifPaths[$index]);
            }
        }
        $condition = $this->pendingConditions[spl_object_id($node)] ?? null;
        if ($condition !== null && $condition[0] === $node) {
            // Last, so an assignment that is the whole condition has already been tracked.
            unset($this->pendingConditions[spl_object_id($node)]);
            foreach ($condition[1] as $index) {
                $this->branchEntries[$index] = $this->variables;
            }
        }
        return null;
    }

    /**
     * Whether the node's body may run or not, or run more than once: an if/elseif/else
     * branch, a loop, a switch case, a catch block, or a short-circuit or conditional expression.
     */
    private static function isBranch(Node $node): bool
    {
        return $node instanceof Stmt\If_
            || $node instanceof Stmt\ElseIf_
            || $node instanceof Stmt\Else_
            || self::isLoop($node)
            || $node instanceof Stmt\Case_
            || $node instanceof Stmt\Catch_
            || $node instanceof Expr\Ternary
            || $node instanceof Expr\Match_
            || $node instanceof Expr\BinaryOp\BooleanAnd
            || $node instanceof Expr\BinaryOp\BooleanOr
            || $node instanceof Expr\BinaryOp\LogicalAnd
            || $node instanceof Expr\BinaryOp\LogicalOr
            || $node instanceof Expr\BinaryOp\Coalesce;
    }

    /**
     * Whether the node is a loop, whose body can see what its last pass assigned.
     */
    private static function isLoop(Node $node): bool
    {
        return $node instanceof Stmt\For_
            || $node instanceof Stmt\Foreach_
            || $node instanceof Stmt\While_
            || $node instanceof Stmt\Do_;
    }

    /**
     * Save the variable map on entering a branch. An elseif or else doesn't see what the
     * branch before it assigned: that is set aside for the end of the `if`, and the branch
     * starts from what held after the conditions before it. A loop body can see the
     * assignments of its previous pass, so every variable assigned anywhere in the loop
     * is forgotten on entry.
     */
    private function enterBranch(Node $node): void
    {
        $if = array_key_last($this->branchEntries);
        if (($node instanceof Stmt\ElseIf_ || $node instanceof Stmt\Else_) && $if !== null) {
            $this->ifPaths[$if] = isset($this->ifPaths[$if]) ? self::merge($this->ifPaths[$if], $this->variables) : $this->variables;
            $this->variables = $this->branchEntries[$if];
        }
        $this->branchEntries[] = $this->variables;
        $own = array_key_last($this->branchEntries);
        if ($node instanceof Stmt\If_) {
            // Every later branch, and the path that takes none, runs after this condition.
            $this->pendingConditions[spl_object_id($node->cond)] = [$node->cond, [$own]];
        } elseif ($node instanceof Stmt\ElseIf_ && $if !== null) {
            // Its own body, the branches after it, and the path that takes none run after it.
            $this->pendingConditions[spl_object_id($node->cond)] = [$node->cond, [$if, $own]];
        }
        if (!self::isLoop($node)) {
            return;
        }
        $writes = $this->finder->find(
            [$node],
            static fn(Node $inner): bool => $inner instanceof Expr\Assign || $inner instanceof Expr\AssignRef || $inner instanceof Expr\AssignOp,
        );
        foreach ($writes as $write) {
            if ($write instanceof Expr\Assign || $write instanceof Expr\AssignRef || $write instanceof Expr\AssignOp) {
                $this->forget($write->var);
            }
        }
    }

    /**
     * The variables two paths agree on: the same class in both, exact only if exact in both.
     *
     * @param array<string, array{string, bool}> $one
     * @param array<string, array{string, bool}> $other
     * @return array<string, array{string, bool}>
     */
    private static function merge(array $one, array $other): array
    {
        $merged = [];
        foreach ($one as $name => [$class, $exact]) {
            if (isset($other[$name]) && $other[$name][0] === $class) {
                $merged[$name] = [$class, $exact && $other[$name][1]];
            }
        }
        return $merged;
    }

    /**
     * Open a function scope; typed parameters seed the variable map, and a
     * getSubscribedEvents() method is read for its event names. An arrow function
     * sees its parent's variables, and a closure sees the ones it imports with `use`.
     */
    private function enterFunction(Node\FunctionLike $node): void
    {
        $name = match (true) {
            $node instanceof Stmt\ClassMethod, $node instanceof Stmt\Function_ => $node->name->toString(),
            default => '{closure}',
        };
        $this->functionStack[] = $name;
        $variables = [];
        if ($node instanceof Expr\ArrowFunction) {
            $variables = $this->variables;
        } elseif ($node instanceof Expr\Closure) {
            foreach ($node->uses as $use) {
                if (is_string($use->var->name) && !$use->byRef && isset($this->variables[$use->var->name])) {
                    $variables[$use->var->name] = $this->variables[$use->var->name];
                }
            }
        }
        foreach ($node->getParams() as $param) {
            if (!$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
                continue;
            }
            // A parameter shadows a variable an arrow function would otherwise capture.
            unset($variables[$param->var->name]);
            $class = $this->parameterClass($param->type);
            if ($class !== null) {
                $variables[$param->var->name] = [$class, false];
            }
        }
        $this->outerVariables[] = $this->variables;
        $this->variables = $variables;

        if ($node instanceof Stmt\ClassMethod && $name === 'getSubscribedEvents') {
            $this->recordSubscriberMap($node);
        }
    }

    /**
     * Remember `$var = new Foo(...)` so a later dispatch($var) resolves to Foo, and
     * `$var = $dispatcher->dispatch($event)`, which returns the event it was given.
     * Any other assignment forgets the variable: an unknown class is better than a stale one.
     */
    private function trackAssignment(Expr\Assign $node): void
    {
        if (!$node->var instanceof Expr\Variable || !is_string($node->var->name)) {
            $this->forget($node->var);
            return;
        }
        $class = null;
        $exact = false;
        if ($node->expr instanceof Expr\New_) {
            $class = $this->classOf($node->expr);
            $exact = $this->isExact($node->expr);
        } elseif (
            ($node->expr instanceof Expr\MethodCall || $node->expr instanceof Expr\NullsafeMethodCall)
            && $node->expr->name instanceof Node\Identifier
            && $node->expr->name->toString() === 'dispatch'
        ) {
            $event = $this->argument($node->expr, 0, 'event');
            $class = $event === null ? null : $this->classOf($event);
            $exact = $event !== null && $this->isExact($event);
        }
        if ($class === null) {
            unset($this->variables[$node->var->name]);
        } else {
            $this->variables[$node->var->name] = [$class, $exact];
        }
    }

    /**
     * Forget every plain variable a write target names: `$e`, `[$e, $f]`, `list(, $e)`.
     * A target such as `$e->x` or `$e[0]` leaves `$e` holding the same object.
     */
    private function forget(Expr $target): void
    {
        if ($target instanceof Expr\Variable) {
            if (is_string($target->name)) {
                unset($this->variables[$target->name]);
            }
            return;
        }
        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $this->forget($item->value);
                }
            }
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
        $method = $node->name->toString();
        $receiver = $this->classOf($node->var);
        if ($receiver !== null && preg_match('/EventDispatcher/i', $receiver) !== 1) {
            // A known object that isn't an event dispatcher, such as a route handler.
            return;
        }
        if ($method === 'dispatch') {
            if ($this->classStack !== [] && isset(self::DISPATCH_WRAPPERS[$this->classStack[array_key_last($this->classStack)]])) {
                // A wrapper forwards its caller's event; the call to the wrapper is the dispatch.
                return;
            }
            $event = $this->argument($node, 0, 'event');
            if ($event === null) {
                return;
            }
            $name = $this->argument($node, 1, 'eventName');
            $this->dispatches[] = new DispatchSite(
                $this->site($node),
                $this->classOf($event),
                $name === null ? null : $this->nameRef($name),
                $this->printer->prettyPrintExpr($node->var),
                $this->isExact($event),
            );
        } elseif ($method === 'addListener') {
            $name = $this->argument($node, 0, 'eventName');
            if ($name !== null && $this->argument($node, 1, 'listener') !== null) {
                $this->listeners[] = new ListenerSite($this->site($node), $this->nameRef($name));
            }
        }
    }

    /**
     * Record a call to a dispatch wrapper as a dispatch of the event it is handed.
     */
    private function recordWrapperCall(Expr\StaticCall $node): void
    {
        if (!$node->class instanceof Node\Name || !$node->name instanceof Node\Identifier) {
            return;
        }
        $wrapper = self::DISPATCH_WRAPPERS[$this->className($node->class)] ?? null;
        if ($wrapper === null || $node->name->toLowerString() !== strtolower($wrapper[0])) {
            return;
        }
        $event = $this->argument($node, $wrapper[1], 'event');
        if ($event === null) {
            return;
        }
        $name = $this->argument($node, $wrapper[2], 'eventName');
        $this->dispatches[] = new DispatchSite(
            $this->site($node),
            $this->classOf($event),
            $name === null ? null : $this->nameRef($name),
            $node->class->getLast() . '::' . $wrapper[0],
            $this->isExact($event),
        );
    }

    /**
     * A call's argument by its parameter name, or by position when it is passed positionally.
     */
    private function argument(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $node, int $position, string $name): ?Expr
    {
        $index = 0;
        foreach ($node->args as $arg) {
            if (!$arg instanceof Node\Arg) {
                return null;
            }
            if ($arg->name !== null) {
                if ($arg->name->toString() === $name) {
                    return $arg->value;
                }
                continue;
            }
            if ($index === $position) {
                return $arg->value;
            }
            $index++;
        }
        return null;
    }

    /**
     * Record the keys of the array a getSubscribedEvents() method returns.
     */
    private function recordSubscriberMap(Stmt\ClassMethod $method): void
    {
        $returns = $this->finder->findInstanceOf($method->stmts ?? [], Stmt\Return_::class);
        $keys = [];
        foreach ($returns as $return) {
            if ($return->expr instanceof Expr\Array_) {
                $this->recordSubscriberKeys($return->expr);
            } elseif ($return->expr instanceof Expr\Variable && is_string($return->expr->name)) {
                // Each return sees its own keys; a key any return can hand back counts once.
                foreach ($this->returnedKeys($method, $return->expr->name, $return) as [$key, $at]) {
                    $keys[spl_object_id($key)] = [$key, $at];
                }
            }
        }
        foreach ($keys as [$key, $at]) {
            $this->recordSubscriberKey($key, $at);
        }
    }

    /**
     * Record each keyed item of a subscriber map literal.
     */
    private function recordSubscriberKeys(Expr\Array_ $map): void
    {
        foreach ($this->mapKeys($map) as [$key, $at]) {
            $this->recordSubscriberKey($key, $at);
        }
    }

    /**
     * The keyed items of a map literal, each with the node that marks its line.
     *
     * @return list<array{Expr, Node}>
     */
    private function mapKeys(Expr\Array_ $map): array
    {
        $keys = [];
        foreach ($map->items as $item) {
            if ($item->key !== null) {
                $keys[] = [$item->key, $item];
            }
        }
        return $keys;
    }

    /**
     * The keys a map variable holds at one return: those given by `$map = [...]`,
     * `$map += [...]`, `$map = array_merge($map, [...])`, `$map[KEY] = ...`, or
     * `$map[KEY][] = ...` before the return, in source order. Keys set under a condition
     * all count, since any of them may be registered; an unconditional `$map = [...]`
     * in the method body replaces the keys collected before it. Nothing is evaluated.
     *
     * @return list<array{Expr, Node}>
     */
    private function returnedKeys(Stmt\ClassMethod $method, string $variable, Stmt\Return_ $return): array
    {
        $unconditional = [];
        foreach ($method->stmts ?? [] as $stmt) {
            if ($stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign) {
                $unconditional[spl_object_id($stmt->expr)] = true;
            }
        }

        $assignments = $this->finder->find(
            $method->stmts ?? [],
            static fn(Node $node): bool => $node instanceof Expr\Assign || $node instanceof Expr\AssignOp\Plus,
        );
        $keys = [];
        foreach ($assignments as $assign) {
            if (!$assign instanceof Expr\Assign && !$assign instanceof Expr\AssignOp\Plus) {
                continue;
            }
            if ($assign->getEndFilePos() >= $return->getStartFilePos()) {
                continue;
            }
            $target = $assign->var;
            if ($target instanceof Expr\Variable && $target->name === $variable) {
                [$added, $replaces] = $this->assignedKeys($assign, $variable);
                $keys = $replaces && isset($unconditional[spl_object_id($assign)]) ? $added : [...$keys, ...$added];
            } elseif ($assign instanceof Expr\Assign && $target instanceof Expr\ArrayDimFetch) {
                $key = $this->rootKey($target, $variable);
                if ($key !== null) {
                    $keys[] = [$key, $assign];
                }
            }
        }
        return $keys;
    }

    /**
     * The keys an assignment to the map variable itself puts in it, and whether it
     * replaces the keys before it: `$map = [...]` replaces, while `$map += [...]` and
     * `$map = array_merge($map, [...])` add.
     *
     * @return array{list<array{Expr, Node}>, bool}
     */
    private function assignedKeys(Expr\Assign|Expr\AssignOp\Plus $assign, string $variable): array
    {
        $value = $assign->expr;
        if ($value instanceof Expr\Array_) {
            return [$this->mapKeys($value), $assign instanceof Expr\Assign];
        }
        if (
            $assign instanceof Expr\Assign
            && $value instanceof Expr\FuncCall
            && $value->name instanceof Node\Name
            && in_array(strtolower($value->name->getLast()), ['array_merge', 'array_merge_recursive', 'array_replace'], true)
        ) {
            $keys = [];
            $keepsOwn = false;
            foreach ($value->args as $arg) {
                if (!$arg instanceof Node\Arg) {
                    continue;
                }
                if ($arg->value instanceof Expr\Array_) {
                    array_push($keys, ...$this->mapKeys($arg->value));
                } elseif ($arg->value instanceof Expr\Variable && $arg->value->name === $variable) {
                    $keepsOwn = true;
                }
            }
            return [$keys, !$keepsOwn];
        }
        // Anything else, such as a call, adds no key we can read and leaves the earlier ones.
        return [[], false];
    }

    /**
     * The outermost key of `$map[KEY] = ...` or `$map[KEY][] = ...`, when the chain
     * starts at the map variable.
     */
    private function rootKey(Expr\ArrayDimFetch $target, string $variable): ?Expr
    {
        while ($target->var instanceof Expr\ArrayDimFetch) {
            $target = $target->var;
        }
        if ($target->dim === null || !$target->var instanceof Expr\Variable || $target->var->name !== $variable) {
            return null;
        }
        return $target->dim;
    }

    /**
     * Record one subscriber map key as a listener at the node's line.
     */
    private function recordSubscriberKey(Expr $key, Node $at): void
    {
        $this->listeners[] = new ListenerSite(
            new CodeSite($this->file, $at->getStartLine(), $this->scope()),
            $this->nameRef($key),
        );
    }

    /**
     * The class of the object passed to dispatch(), when the source makes it plain.
     */
    private function classOf(Expr $expr): ?string
    {
        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
            return $this->className($expr->class);
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->variables[$expr->name][0] ?? null;
        }
        return null;
    }

    /**
     * Whether the object is known to be exactly the class classOf() gives, not a subclass of it.
     */
    private function isExact(Expr $expr): bool
    {
        if ($expr instanceof Expr\New_) {
            // `new static()` builds whichever subclass the method was called on.
            return $expr->class instanceof Node\Name && $expr->class->toLowerString() !== 'static';
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->variables[$expr->name][1] ?? false;
        }
        return false;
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
            $class = $this->className($expr->class);
            $constant = $expr->name->toString();
            return new EventNameRef($class . '::' . $constant, $class, $constant);
        }
        return new EventNameRef(
            $this->printer->prettyPrintExpr($expr),
            literal: $expr instanceof Node\Scalar\String_ ? $expr->value : null,
        );
    }

    /**
     * The one class a parameter type names: `Foo`, `?Foo`, or `Foo|null`. A union of
     * classes names none, since the object could be any of them.
     */
    private function parameterClass(Node\Identifier|Node\Name|Node\ComplexType|null $type): ?string
    {
        if ($type instanceof Node\NullableType) {
            $type = $type->type;
        }
        if ($type instanceof Node\UnionType) {
            $names = array_values(array_filter(
                $type->types,
                static fn(Node $member): bool => !($member instanceof Node\Identifier && $member->toLowerString() === 'null'),
            ));
            $type = count($names) === 1 ? $names[0] : null;
        }
        return $type instanceof Node\Name ? $this->className($type) : null;
    }

    /**
     * A class name, with `self` and `static` read as the enclosing class and `parent`
     * as the class it extends.
     */
    private function className(Node\Name $name): string
    {
        $text = $name->toString();
        $lower = strtolower($text);
        if (in_array($lower, ['self', 'static'], true) && $this->classStack !== []) {
            return $this->classStack[array_key_last($this->classStack)];
        }
        if ($lower === 'parent' && $this->parentStack !== []) {
            return $this->parentStack[array_key_last($this->parentStack)] ?? $text;
        }
        return $text;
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
     * Collect a class's, interface's, or trait's constants, public methods, and public
     * properties, and the interfaces and traits it takes constants from.
     */
    private function classInfo(Stmt\Class_|Stmt\Interface_|Stmt\Trait_ $node): ClassInfo
    {
        $constants = [];
        foreach ($node->getConstants() as $group) {
            // A listener can only use a public constant.
            if (!$group->isPublic()) {
                continue;
            }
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

        $interfaces = match (true) {
            $node instanceof Stmt\Class_ => $node->implements,
            $node instanceof Stmt\Interface_ => $node->extends,
            default => [],
        };
        $traits = [];
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $traits[] = $trait->toString();
            }
        }

        return new ClassInfo(
            $node->namespacedName?->toString() ?? ($node->name?->toString() ?? ''),
            new CodeSite($this->file, $node->getStartLine(), self::FILE_SCOPE),
            $node instanceof Stmt\Class_ ? $node->extends?->toString() : null,
            $node instanceof Stmt\Class_ && $node->isAbstract(),
            $node instanceof Stmt\Class_ && $node->isFinal(),
            self::docSummary($node->getDocComment()),
            $constants,
            $methods,
            $properties,
            array_values(array_map(static fn(Node\Name $name): string => $name->toString(), $interfaces)),
            $traits,
        );
    }

    /**
     * A parameter as source text: `Type $name = default`.
     */
    private function paramText(Node\Param $param): string
    {
        $text = $this->typedName($param->type, $param->var, $param->variadic, $param->byRef);
        if ($param->default !== null) {
            $text .= ' = ' . $this->printer->prettyPrintExpr($param->default);
        }
        return $text;
    }

    /**
     * `Type $name` for a parameter or promoted property, with `&` and `...` when they apply.
     */
    private function typedName(
        Node\Identifier|Node\Name|Node\ComplexType|null $type,
        Expr\Variable|Expr\Error $var,
        bool $variadic = false,
        bool $byRef = false,
    ): string {
        $name = $var instanceof Expr\Variable && is_string($var->name) ? $var->name : '?';
        return trim($this->typeText($type) . ' ' . ($byRef ? '&' : '') . ($variadic ? '...' : '') . '$' . $name);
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
