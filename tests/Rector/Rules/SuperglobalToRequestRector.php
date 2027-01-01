<?php

/**
 * Rector rule to replace reads of $_GET, $_POST and $_COOKIE with reads of the
 * CurrentRequest input bags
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
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Expr\Empty_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Expression;
use Rector\NodeTypeResolver\Node\AttributeKey;
use Rector\PhpParser\Node\FileNode;
use Rector\PhpParser\Node\Value\ValueResolver;
use Rector\Rector\AbstractRector;
use Rector\Reflection\ReflectionResolver;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

/**
 * A Request is a snapshot, and InputString::of() reads an array as null, so
 * the rule converts a read only when neither can matter. It leaves alone:
 *
 * - every read of a superglobal the file also writes
 * - every read of a key the file uses as an array
 * - reads in functions and classes, which should be passed the value
 * - reads before the file loads globals.php or the Composer autoloader, and
 *   files that load neither
 *
 * It cannot see a key that another file writes or posts as an array. Check for
 * those before removing a path from the rule's skip list in rector.php.
 */
final class SuperglobalToRequestRector extends AbstractRector
{
    use InputBagReads;

    private const SUPERGLOBAL_TO_BAG = [
        '_GET' => 'query',
        '_POST' => 'request',
        '_COOKIE' => 'cookies',
    ];

    /**
     * The current file's reads that are safe to convert, and the bag each reads
     *
     * @var \WeakMap<ArrayDimFetch, string>
     */
    private \WeakMap $convertible;

    public function __construct(
        private readonly ReflectionResolver $reflectionResolver,
        private readonly ValueResolver $valueResolver,
    ) {
        $this->convertible = new \WeakMap();
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Replace $_GET, $_POST and $_COOKIE reads with reads of the CurrentRequest bags',
            [
                new CodeSample(
                    <<<'CODE_SAMPLE'
require_once 'interface/globals.php';

$name = $_POST['name'];
$mode = $_GET['mode'] ?? 'view';
$id = isset($_GET['id']) ? trim((string) $_GET['id']) : '';
$saving = !empty($_POST['save']) && isset($_POST['form']);
CODE_SAMPLE
                    ,
                    <<<'CODE_SAMPLE'
require_once 'interface/globals.php';

$name = InputString::of(CurrentRequest::get()->request, 'name');
$mode = InputString::of(CurrentRequest::get()->query, 'mode') ?? 'view';
$id = trim(InputString::of(CurrentRequest::get()->query, 'id') ?? '');
$saving = !InputString::isBlank(CurrentRequest::get()->request, 'save') && CurrentRequest::get()->request->has('form');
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
        return [FileNode::class, Ternary::class, Coalesce::class, Isset_::class, Empty_::class, ArrayDimFetch::class];
    }

    /**
     * @param FileNode|Ternary|Coalesce|Isset_|Empty_|ArrayDimFetch $node
     */
    public function refactor(Node $node): ?Node
    {
        if ($node instanceof FileNode) {
            $this->convertible = $this->findConvertibleReads($node);
            return null;
        }
        if ($node instanceof Ternary) {
            return $this->refactorIssetGuard($node);
        }
        if ($node instanceof Coalesce) {
            return $this->valueResolver->isNull($node->right) ? $this->callFor('of', $node->left) : null;
        }
        if ($node instanceof Isset_) {
            return $this->refactorIsset($node);
        }
        if ($node instanceof Empty_) {
            return $this->callFor('isBlank', $node->expr);
        }
        // An isset() operand has to stay a variable; refactorIsset() replaces the whole call.
        if ($node->getAttribute(AttributeKey::IS_ISSET_VAR) === true) {
            return null;
        }
        return $this->callFor('of', $node);
    }

    /**
     * Rewrite `isset($_GET['k']) ? $_GET['k'] : $else` as `of('k') ?? $else`,
     * and `isset($_GET['k']) ? trim((string) $_GET['k']) : ''` as
     * `trim(of('k') ?? '')`. A null $else adds nothing, because of() already
     * returns null for a missing key.
     */
    private function refactorIssetGuard(Ternary $node): ?Expr
    {
        if (!$node->cond instanceof Isset_ || count($node->cond->vars) !== 1 || !$node->if instanceof Expr) {
            return null;
        }
        $guarded = $node->cond->vars[0];
        $replacement = $this->callFor('of', $guarded);
        if (!$replacement instanceof StaticCall) {
            return null;
        }
        if ($this->nodeComparator->areNodesEqual($guarded, $node->if)) {
            return $this->valueResolver->isNull($node->else) ? $replacement : new Coalesce($replacement, $node->else);
        }

        $call = $node->if;
        if (!$call instanceof FuncCall || !$this->isName($call, 'trim') || $call->isFirstClassCallable()) {
            return null;
        }
        if (count($call->getArgs()) !== 1 || !$node->else instanceof String_ || $node->else->value !== '') {
            return null;
        }
        $trimmed = $call->getArgs()[0]->value;
        if ($trimmed instanceof Cast\String_) {
            $trimmed = $trimmed->expr;
        }
        if (!$this->nodeComparator->areNodesEqual($guarded, $trimmed)) {
            return null;
        }
        $call->args = [new Arg(new Coalesce($replacement, $node->else))];
        return $call;
    }

    private function refactorIsset(Isset_ $node): ?MethodCall
    {
        $read = $node->vars[0];
        if (count($node->vars) !== 1 || !$read instanceof ArrayDimFetch || !$read->dim instanceof Expr) {
            return null;
        }
        $bag = $this->convertible[$read] ?? null;
        return $bag === null ? null : new MethodCall($this->bagFetch($bag), 'has', [new Arg($read->dim)]);
    }

    /**
     * The InputString call that replaces $read, or null when it is not safe to convert.
     */
    private function callFor(string $method, Expr $read): ?StaticCall
    {
        if (!$read instanceof ArrayDimFetch || !$read->dim instanceof Expr) {
            return null;
        }
        $bag = $this->convertible[$read] ?? null;
        return $bag === null ? null : $this->inputStringCall($method, $bag, $read->dim);
    }

    /**
     * @return \WeakMap<ArrayDimFetch, string>
     */
    private function findConvertibleReads(FileNode $file): \WeakMap
    {
        /** @var \WeakMap<ArrayDimFetch, string> $convertible */
        $convertible = new \WeakMap();

        $bootstrapEnd = $this->findBootstrapEnd($file);
        if (
            $bootstrapEnd === null
            || !$this->shortNameIsFree(CurrentRequest::class)
            || !$this->shortNameIsFree(InputString::class)
        ) {
            return $convertible;
        }

        $uses = SuperglobalUseCollector::collect(
            $file->stmts,
            array_keys(self::SUPERGLOBAL_TO_BAG),
            $this->takesReference(...),
        );
        $written = [];
        $arrayKeys = [];
        foreach ($uses as $use) {
            if ($use->isWrite) {
                $written[$use->superglobal] = true;
            }
            if ($use->isArray && $use->key !== null) {
                $arrayKeys[$use->superglobal][$use->key] = true;
            }
        }
        foreach ($uses as $use) {
            if (
                $use->read instanceof ArrayDimFetch
                && $use->read->getStartFilePos() > $bootstrapEnd
                && !isset($written[$use->superglobal])
                && !isset($arrayKeys[$use->superglobal][$use->key])
            ) {
                $convertible[$use->read] = self::SUPERGLOBAL_TO_BAG[$use->superglobal];
            }
        }
        return $convertible;
    }

    /**
     * Whether $call may take $arg by reference. A callee that Rector cannot
     * resolve, such as `$callback($_GET['k'])`, might, so it counts.
     */
    private function takesReference(CallLike $call, Arg $arg): bool
    {
        $reflection = $this->reflectionResolver->resolveFunctionLikeReflectionFromCall($call);
        if ($reflection === null) {
            return true;
        }
        $position = array_find_key($call->getArgs(), static fn (Arg $candidate): bool => $candidate === $arg);
        foreach ($reflection->getVariants() as $variant) {
            foreach ($variant->getParameters() as $index => $parameter) {
                $matches = $arg->name instanceof Identifier
                    ? $arg->name->toString() === $parameter->getName() || $parameter->isVariadic()
                    : $index === $position || ($parameter->isVariadic() && $index < $position);
                if ($matches && $parameter->passedByReference()->yes()) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The offset where the file has loaded globals.php or the autoloader, or
     * null when no include that always runs does so.
     */
    private function findBootstrapEnd(FileNode $file): ?int
    {
        foreach ($file->stmts as $stmt) {
            if ($stmt instanceof Expression && $this->loadsBootstrap($stmt->expr)) {
                return $stmt->getEndFilePos();
            }
        }
        return null;
    }

    private function loadsBootstrap(Expr $expr): bool
    {
        if (!$expr instanceof Include_) {
            return false;
        }
        $path = $expr->expr;
        while ($path instanceof Concat) {
            $path = $path->right;
        }
        return $path instanceof String_ && in_array(basename($path->value), ['globals.php', 'autoload.php'], true);
    }
}
