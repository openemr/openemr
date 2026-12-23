<?php

/**
 * Rector rule to replace a raw `filter_input()` string read that has a fallback
 * (`?? $default` or `?: $default`) with a read of the CurrentRequest input bag
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Rector\Rules;

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeFinder;
use Rector\Rector\AbstractRector;
use Rector\StaticTypeMapper\ValueObject\Type\AliasedObjectType;
use Rector\StaticTypeMapper\ValueObject\Type\FullyQualifiedObjectType;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

/**
 * The rule rewrites only the fallback forms, because there the result keeps
 * its meaning. `filter_input()` with no filter returns the string, `null` when the
 * key is absent, or `false` when the client sent an array; `InputString::of()`
 * returns the string or `null`. Under `?:` the two read the same. Under `??`
 * an array used to leak through as `false` and now takes the fallback.
 */
final class FilterInputToRequestRector extends AbstractRector
{
    /**
     * Map of filter_input() source constant to the Request property holding that input
     */
    private const SOURCE_TO_BAG = [
        'INPUT_GET' => 'query',
        'INPUT_POST' => 'request',
        'INPUT_COOKIE' => 'cookies',
    ];

    /**
     * Map of filter_input() source constant to the superglobal an isset() guard checks
     */
    private const SOURCE_TO_SUPERGLOBAL = [
        'INPUT_GET' => '_GET',
        'INPUT_POST' => '_POST',
        'INPUT_COOKIE' => '_COOKIE',
    ];

    /**
     * Filters that return the raw string, which is what InputString::of() returns
     */
    private const RAW_FILTERS = ['FILTER_DEFAULT', 'FILTER_UNSAFE_RAW'];

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Replace filter_input() string reads that have a fallback or an isset() guard with InputString::of() on the CurrentRequest bag',
            [
                new CodeSample(
                    <<<'CODE_SAMPLE'
$mode = filter_input(INPUT_GET, 'mode') ?? 'view';
$name = filter_input(INPUT_POST, 'name', FILTER_UNSAFE_RAW) ?: '';
$file = isset($_GET['file']) ? filter_input(INPUT_GET, 'file') : '';
CODE_SAMPLE
                    ,
                    <<<'CODE_SAMPLE'
$mode = InputString::of(CurrentRequest::get()->query, 'mode') ?? 'view';
$name = InputString::of(CurrentRequest::get()->request, 'name') ?: '';
$file = InputString::of(CurrentRequest::get()->query, 'file') ?? '';
CODE_SAMPLE
                ),
            ]
        );
    }

    /**
     * @return array<class-string<Node>>
     */
    public function getNodeTypes(): array
    {
        return [Coalesce::class, Ternary::class];
    }

    /**
     * @param Coalesce|Ternary $node
     */
    public function refactor(Node $node): ?Node
    {
        if ($node instanceof Ternary) {
            if ($node->if instanceof Expr) {
                return $this->refactorIssetGuard($node->cond, $node->if, $node->else);
            }
            $replacement = $this->replacementFor($node->cond);
            if (!$replacement instanceof Expr) {
                return null;
            }
            $node->cond = $replacement;
            return $node;
        }

        $replacement = $this->replacementFor($node->left);
        if (!$replacement instanceof Expr) {
            return null;
        }
        $node->left = $replacement;
        return $node;
    }

    /**
     * Rewrite `isset($_GET['k']) ? filter_input(INPUT_GET, 'k') : $else` as
     * `InputString::of(..., 'k') ?? $else`. The guard and the read must name
     * the same superglobal and the same literal key, so the guard only stands
     * in for the null check that `??` makes.
     */
    private function refactorIssetGuard(Expr $cond, Expr $if, Expr $else): ?Coalesce
    {
        if (!$cond instanceof Isset_ || count($cond->vars) !== 1) {
            return null;
        }
        $guarded = $cond->vars[0];
        if (
            !$guarded instanceof ArrayDimFetch
            || !$guarded->var instanceof Variable
            || !is_string($guarded->var->name)
            || !$guarded->dim instanceof String_
        ) {
            return null;
        }
        if (!$if instanceof FuncCall || $if->isFirstClassCallable()) {
            return null;
        }
        $args = $if->getArgs();
        if (count($args) < 2 || !$args[1]->value instanceof String_) {
            return null;
        }
        $source = $this->constantName($args[0]->value);
        if ($source === null || (self::SOURCE_TO_SUPERGLOBAL[$source] ?? null) !== $guarded->var->name) {
            return null;
        }
        if ($args[1]->value->value !== $guarded->dim->value) {
            return null;
        }

        $replacement = $this->replacementFor($if);
        if (!$replacement instanceof Expr) {
            return null;
        }
        return new Coalesce($replacement, $else);
    }

    /**
     * The InputString::of() call that reads what $expr reads, or null when
     * $expr is not a raw filter_input() string read.
     */
    private function replacementFor(Expr $expr): ?StaticCall
    {
        if (!$expr instanceof FuncCall || !$expr->name instanceof Name) {
            return null;
        }
        if (strcasecmp($expr->name->toString(), 'filter_input') !== 0) {
            return null;
        }

        // getArgs() asserts the call is not a first-class callable, so check first.
        if ($expr->isFirstClassCallable()) {
            return null;
        }
        $args = $expr->getArgs();
        if (count($args) !== count($expr->args)) {
            return null;
        }
        foreach ($args as $arg) {
            if ($arg->name instanceof Identifier || $arg->unpack || $arg->byRef) {
                return null;
            }
        }

        $bag = $this->bagFor($args);
        if ($bag === null || !$args[1]->value instanceof String_) {
            return null;
        }

        if (!$this->shortNameIsFree(CurrentRequest::class) || !$this->shortNameIsFree(InputString::class)) {
            return null;
        }

        $this->queueImport(CurrentRequest::class);
        $this->queueImport(InputString::class);

        return new StaticCall(
            new Name('InputString'),
            'of',
            [
                new Arg(new PropertyFetch(
                    new StaticCall(new Name('CurrentRequest'), 'get'),
                    $bag,
                )),
                new Arg($args[1]->value),
            ],
        );
    }

    /**
     * The Request property for a filter_input() call whose source, filter and
     * options leave a plain string read, or null for any other call.
     *
     * @param list<Arg> $args
     */
    private function bagFor(array $args): ?string
    {
        $count = count($args);
        if ($count < 2 || $count > 4) {
            return null;
        }

        $source = $this->constantName($args[0]->value);
        if ($source === null || !isset(self::SOURCE_TO_BAG[$source])) {
            return null;
        }

        if ($count >= 3 && !in_array($this->constantName($args[2]->value), self::RAW_FILTERS, true)) {
            return null;
        }

        // FILTER_REQUIRE_SCALAR turns an array into false, as the default does.
        if ($count === 4 && $this->constantName($args[3]->value) !== 'FILTER_REQUIRE_SCALAR') {
            return null;
        }

        return self::SOURCE_TO_BAG[$source];
    }

    private function constantName(Expr $expr): ?string
    {
        if (!$expr instanceof ConstFetch) {
            return null;
        }
        return strtoupper(ltrim($expr->name->toString(), '\\'));
    }

    /**
     * Whether the rewrite can name $className by its short name: the file
     * declares no class-like with that name, no import binds the name to
     * another class, and the file does not import the class under an alias,
     * which would leave the short name unbound.
     *
     * @param class-string $className
     */
    private function shortNameIsFree(string $className): bool
    {
        $fileNode = $this->getFile()->getFileNode();
        if ($fileNode === null) {
            return false;
        }
        // With several namespace blocks Rector reports only the root's imports,
        // so the checks below could not see them all.
        if ($fileNode->isNamespaced() && !$fileNode->getNamespace() instanceof Namespace_) {
            return false;
        }
        $wanted = new FullyQualifiedObjectType($className);
        // PHP rejects a conflicting declaration anywhere in the file, even in
        // an if block or a function body that never runs.
        $declared = (new NodeFinder())->findFirst(
            $fileNode->stmts,
            static fn (Node $node): bool => $node instanceof ClassLike
                && $node->name instanceof Identifier
                && strcasecmp($node->name->toString(), $wanted->getShortName()) === 0,
        );
        if ($declared !== null) {
            return false;
        }
        foreach ($fileNode->resolveUsedImportTypes() as $import) {
            $importedClass = $import instanceof AliasedObjectType
                ? $import->getFullyQualifiedName()
                : $import->getClassName();
            $sameClass = strcasecmp($importedClass, $className) === 0;
            $sameShortName = strcasecmp($import->getShortName(), $wanted->getShortName()) === 0;
            if ($sameClass !== $sameShortName) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param class-string $className
     */
    private function queueImport(string $className): void
    {
        $fileNode = $this->getFile()->getFileNode();
        $type = new FullyQualifiedObjectType($className);
        if ($fileNode === null || $fileNode->hasImport($type)) {
            return;
        }
        $fileNode->getPendingImports()->addUseImport($type);
    }
}
