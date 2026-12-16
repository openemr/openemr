<?php

/**
 * Rector rule that adds declare(strict_types=1) to files where it is safe
 *
 * Reuses the check behind Rector's SafeDeclareStrictTypesRector: a file
 * qualifies only when the native type of every call and attribute argument,
 * return value and typed-property assignment already matches its declared
 * type, so PHP has nothing left to coerce. Rector's rule puts the declaration
 * above the file header; this one puts it below, where the repo's files have it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Rector\Rules;

use Composer\Pcre\Preg;
use PhpParser\Comment;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Const_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Nop;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParameterReflection;
use Rector\NodeTypeResolver\PHPStan\ParametersAcceptorSelectorVariantsWrapper;
use Rector\PhpParser\Node\BetterNodeFinder;
use Rector\PhpParser\Node\FileNode;
use Rector\PHPStan\ScopeFetcher;
use Rector\Rector\AbstractRector;
use Rector\Reflection\ReflectionResolver;
use Rector\TypeDeclaration\NodeAnalyzer\DeclareStrictTypeFinder;
use Rector\TypeDeclaration\NodeAnalyzer\StrictTypeSafetyChecker;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

/**
 * @see \OpenEMR\Rector\Rules\SafeDeclareStrictTypesRectorTest
 */
final class SafeDeclareStrictTypesRector extends AbstractRector
{
    public function __construct(
        private readonly DeclareStrictTypeFinder $declareStrictTypeFinder,
        private readonly StrictTypeSafetyChecker $strictTypeSafetyChecker,
        private readonly BetterNodeFinder $betterNodeFinder,
        private readonly ReflectionResolver $reflectionResolver,
    ) {
    }

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Add declare(strict_types=1) after the file header when no call, return or property assignment in the file relies on scalar coercion',
            [
                new CodeSample(
                    <<<'CODE_SAMPLE'
<?php

/**
 * File header
 */

namespace App;

function acceptsInt(int $value): void
{
}
CODE_SAMPLE
                    ,
                    <<<'CODE_SAMPLE'
<?php

/**
 * File header
 */

declare(strict_types=1);

namespace App;

function acceptsInt(int $value): void
{
}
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
        return [FileNode::class];
    }

    /**
     * @param FileNode $node
     */
    public function refactor(Node $node): ?FileNode
    {
        $first = $node->stmts[0] ?? null;
        if ($first === null || $this->getFile()->containsHTML()) {
            return null;
        }
        if ($this->declareStrictTypeFinder->hasDeclareStrictTypes($node)) {
            return null;
        }
        $split = self::splitHeader($first);
        if ($split === null) {
            return null;
        }
        if (!$this->strictTypeSafetyChecker->isFileStrictTypeSafe($node) || $this->hasUncheckedPropertyWrite($node)) {
            return null;
        }

        // The parser attaches the file header comment to the first statement.
        // Move it to a statement of its own so the declaration prints below
        // it. An empty Nop prints as a blank line.
        [$header, $own] = $split;
        $headerStmts = [];
        if ($header !== []) {
            $first->setAttribute('comments', $own);
            $headerStmts = [new Nop(['comments' => $header]), new Nop()];
        }

        $declare = $this->nodeFactory->createDeclaresStrictType();
        $node->stmts = [...$headerStmts, $declare, new Nop(), ...$node->stmts];
        return $node;
    }

    /**
     * Split the first statement's comments into the file header, which goes
     * above the declaration, and the statement's own docblock, which stays
     * with it so reflection and PHPDoc types still see it.
     *
     * @return ?array{list<Comment>, list<Comment>} null when one docblock could be either
     */
    private static function splitHeader(Stmt $first): ?array
    {
        $comments = array_values($first->getComments());
        $last = end($comments);
        if (!$last instanceof Doc || !self::ownsDocComment($first, $last)) {
            return [$comments, []];
        }
        array_pop($comments);
        if ($comments === []) {
            return null;
        }
        return [$comments, [$last]];
    }

    private static function ownsDocComment(Stmt $stmt, Doc $doc): bool
    {
        if ($stmt instanceof ClassLike || $stmt instanceof Function_ || $stmt instanceof Const_) {
            return true;
        }
        // An inline `@var` (or `@phpstan-var`) types the expression it sits on.
        return $stmt instanceof Expression && Preg::isMatch('/@(?:phpstan-|psalm-)?var\s/', $doc->getText());
    }

    /**
     * StrictTypeSafetyChecker checks only `$obj->prop = value`. A typed
     * property can also be written by destructuring, a compound operator,
     * an increment or decrement, a reference, a foreach target or a
     * by-reference argument, and each of those coerces the same way. Treat
     * any such write as unsafe.
     */
    private function hasUncheckedPropertyWrite(FileNode $node): bool
    {
        $writes = $this->betterNodeFinder->findInstancesOf($node->stmts, [
            Assign::class, AssignOp::class, AssignRef::class, PreInc::class, PostInc::class, PreDec::class, PostDec::class, Foreach_::class, CallLike::class,
        ]);
        foreach ($writes as $write) {
            $unchecked = match (true) {
                $write instanceof Assign => ($write->var instanceof List_ || $write->var instanceof Array_)
                    && $this->containsPropertyFetch($write->var),
                $write instanceof AssignOp, $write instanceof PreInc, $write instanceof PostInc,
                $write instanceof PreDec, $write instanceof PostDec => self::isPropertyFetch($write->var),
                $write instanceof AssignRef => self::isPropertyFetch($write->var) || self::isPropertyFetch($write->expr),
                $write instanceof Foreach_ => $this->containsPropertyFetch($write->valueVar)
                    || ($write->keyVar !== null && $this->containsPropertyFetch($write->keyVar)),
                $write instanceof CallLike => $this->passesPropertyByReference($write),
                default => false,
            };
            if ($unchecked) {
                return true;
            }
        }
        return false;
    }

    private function passesPropertyByReference(CallLike $call): bool
    {
        if ($call->isFirstClassCallable()) {
            return false;
        }
        $args = $call->getArgs();
        $propertyArgs = array_filter($args, static fn(Arg $arg): bool => self::isPropertyFetch($arg->value));
        if ($propertyArgs === []) {
            return false;
        }
        $reflection = $this->reflectionResolver->resolveFunctionLikeReflectionFromCall($call);
        if (!$reflection instanceof FunctionReflection && !$reflection instanceof MethodReflection) {
            return true;
        }
        $parameters = ParametersAcceptorSelectorVariantsWrapper::select($reflection, $call, ScopeFetcher::fetch($call))->getParameters();
        foreach ($propertyArgs as $position => $arg) {
            $parameter = self::parameterFor($arg, $position, $parameters);
            if (!$parameter instanceof ParameterReflection || !$parameter->passedByReference()->no()) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<ParameterReflection> $parameters
     */
    private static function parameterFor(Arg $arg, int $position, array $parameters): ?ParameterReflection
    {
        if ($arg->name !== null) {
            foreach ($parameters as $parameter) {
                if ($parameter->getName() === $arg->name->name) {
                    return $parameter;
                }
            }
            return null;
        }
        $last = end($parameters);
        return $parameters[$position] ?? ($last !== false && $last->isVariadic() ? $last : null);
    }

    private function containsPropertyFetch(Node $node): bool
    {
        return self::isPropertyFetch($node)
            || $this->betterNodeFinder->hasInstancesOf($node, [PropertyFetch::class, NullsafePropertyFetch::class, StaticPropertyFetch::class]);
    }

    private static function isPropertyFetch(Node $node): bool
    {
        return $node instanceof PropertyFetch || $node instanceof NullsafePropertyFetch || $node instanceof StaticPropertyFetch;
    }
}
