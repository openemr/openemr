<?php

/**
 * Rector rule to replace an if/elseif/else chain that compares one subject
 * against literals, and assigns or returns in every branch, with a match
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Rector\Rules;

use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use Rector\PHPStan\ScopeFetcher;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

/**
 * Converts only chains whose meaning a match keeps exactly: every condition
 * compares the same side-effect-free subject with literals, every branch is
 * one assignment to the same target (or one return), and an else exists, so
 * the match never throws UnhandledMatchError where the chain did nothing.
 *
 * @see \OpenEMR\Rector\Rules\IfElseIfChainToMatchRectorTest
 */
class IfElseIfChainToMatchRector extends AbstractRector
{
    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Replace an if/elseif/else chain over one subject with a match expression',
            [
                new CodeSample(
                    <<<'CODE_SAMPLE'
if ($type === 'a' || $type === 'b') {
    $label = 'first';
} elseif ($type === 'c') {
    $label = 'second';
} else {
    $label = 'other';
}
CODE_SAMPLE
                    ,
                    <<<'CODE_SAMPLE'
$label = match ($type) {
    'a', 'b' => 'first',
    'c' => 'second',
    default => 'other',
};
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
        return [If_::class];
    }

    /**
     * @param If_ $node
     */
    public function refactor(Node $node): ?Node
    {
        if (!$node->else instanceof Stmt\Else_ || $node->elseifs === []) {
            return null;
        }

        $branches = [[$node->cond, $node->stmts]];
        foreach ($node->elseifs as $elseIf) {
            if ($elseIf->getComments() !== []) {
                return null;
            }
            $branches[] = [$elseIf->cond, $elseIf->stmts];
        }
        if ($node->else->getComments() !== []) {
            return null;
        }

        $elseBody = $this->singleBody($node->else->stmts);
        if ($elseBody === null) {
            return null;
        }
        [$kind, $target, $defaultExpr] = $elseBody;
        if ($kind === 'return' && $this->mayReturnByReference($node)) {
            return null;
        }
        if ($target instanceof Expr && !$this->isPlainTarget($target)) {
            return null;
        }

        $subject = null;
        $seenValues = [];
        $arms = [];
        foreach ($branches as [$cond, $stmts]) {
            $body = $this->singleBody($stmts);
            if ($body === null || $body[0] !== $kind || !$this->sameTarget($target, $body[1])) {
                return null;
            }

            $parsed = $this->parseCondition($cond);
            if ($parsed === null) {
                return null;
            }
            [$condSubject, $values] = $parsed;
            if ($subject === null) {
                $subject = $condSubject;
            } elseif (!$this->nodeComparator->areNodesEqual($subject, $condSubject)) {
                return null;
            }

            foreach ($values as $value) {
                foreach ($seenValues as $seen) {
                    if ($this->nodeComparator->areNodesEqual($seen, $value)) {
                        return null;
                    }
                }
                $seenValues[] = $value;
            }

            $arms[] = new MatchArm($values, $body[2]);
        }
        if (!$subject instanceof Expr) {
            return null;
        }
        $arms[] = new MatchArm(null, $defaultExpr);

        $match = new Match_($subject, $arms);
        $replacement = $kind === 'return' || !$target instanceof Expr
            ? new Return_($match)
            : new Expression(new Assign($target, $match));
        $replacement->setAttribute('comments', $node->getComments());

        return $replacement;
    }

    /**
     * Read a branch that is exactly one plain assignment or one return.
     *
     * @param array<Stmt> $stmts
     * @return array{'assign', Expr, Expr}|array{'return', null, Expr}|null
     */
    private function singleBody(array $stmts): ?array
    {
        if (count($stmts) !== 1 || $stmts[0]->getComments() !== []) {
            return null;
        }
        $stmt = $stmts[0];
        if ($stmt instanceof Return_ && $stmt->expr instanceof Expr) {
            return ['return', null, $stmt->expr];
        }
        if ($stmt instanceof Expression && $stmt->expr instanceof Assign) {
            return ['assign', $stmt->expr->var, $stmt->expr->expr];
        }

        return null;
    }

    private function sameTarget(?Expr $expected, ?Expr $actual): bool
    {
        if (!$expected instanceof Expr || !$actual instanceof Expr) {
            return $expected === $actual;
        }

        return $this->nodeComparator->areNodesEqual($expected, $actual);
    }

    /**
     * Read a condition as one subject compared with one or more literals.
     *
     * @return array{Expr, non-empty-list<Expr>}|null
     */
    private function parseCondition(Expr $cond): ?array
    {
        if ($cond instanceof BooleanOr) {
            $left = $this->parseCondition($cond->left);
            $right = $this->parseCondition($cond->right);
            if ($left === null || $right === null || !$this->nodeComparator->areNodesEqual($left[0], $right[0])) {
                return null;
            }

            return [$left[0], [...$left[1], ...$right[1]]];
        }

        if ($cond instanceof Identical || $cond instanceof Equal) {
            [$subject, $value] = $this->isLiteral($cond->right)
                ? [$cond->left, $cond->right]
                : [$cond->right, $cond->left];
            if (!$this->isLiteral($value) || !$this->isSubject($subject)) {
                return null;
            }
            if ($cond instanceof Equal && !$this->looseMatchesStrict($subject, $value)) {
                return null;
            }

            return [$subject, [$value]];
        }

        if ($cond instanceof FuncCall) {
            return $this->parseInArray($cond);
        }

        return null;
    }

    /**
     * @return array{Expr, non-empty-list<Expr>}|null
     */
    private function parseInArray(FuncCall $call): ?array
    {
        if (!$this->isName($call, 'in_array') || $call->isFirstClassCallable()) {
            return null;
        }
        $args = $call->getArgs();
        $argCount = count($args);
        if ($argCount !== 2 && $argCount !== 3) {
            return null;
        }
        foreach ($args as $arg) {
            if ($arg->unpack || $arg->name instanceof Identifier) {
                return null;
            }
        }

        $strict = false;
        if ($argCount === 3) {
            $flag = $args[2]->value;
            if (!$flag instanceof ConstFetch || !$this->isName($flag, 'true')) {
                return null;
            }
            $strict = true;
        }

        $subject = $args[0]->value;
        $haystack = $args[1]->value;
        if (!$this->isSubject($subject) || !$haystack instanceof Array_ || $haystack->items === []) {
            return null;
        }

        $values = [];
        foreach ($haystack->items as $item) {
            if (!$item instanceof ArrayItem || $item->key !== null || $item->byRef || $item->unpack) {
                return null;
            }
            // in_array() evaluates every entry, but a match arm stops at the
            // first hit, so allow only entries whose evaluation can't fail or
            // trigger autoloading.
            if (!$item->value instanceof String_ && !$item->value instanceof Int_) {
                return null;
            }
            if (!$strict && !$this->looseMatchesStrict($subject, $item->value)) {
                return null;
            }
            $values[] = $item->value;
        }

        return [$subject, $values];
    }

    private function isLiteral(Expr $expr): bool
    {
        if ($expr instanceof String_ || $expr instanceof Int_) {
            return true;
        }

        return $expr instanceof ClassConstFetch
            && $expr->class instanceof Name
            && $expr->name instanceof Identifier
            && $expr->name->toLowerString() !== 'class';
    }

    /**
     * Allow only subjects that read a value without running code, because the
     * chain reads the subject once per condition and the match reads it once.
     * A property read can call __get() or a hook, and an offset read on an
     * object calls offsetGet(), so an offset read needs a native array base.
     */
    private function isSubject(Expr $expr): bool
    {
        if ($expr instanceof Variable) {
            return is_string($expr->name);
        }
        if ($expr instanceof StaticPropertyFetch) {
            return $expr->class instanceof Name && $expr->name instanceof Node\VarLikeIdentifier;
        }
        if ($expr instanceof ArrayDimFetch) {
            return $this->isPlainDim($expr->dim)
                && $this->isSubject($expr->var)
                && $this->nodeTypeResolver->getNativeType($expr->var)->isArray()->yes();
        }

        return false;
    }

    /**
     * Allow only assignment targets whose evaluation has no side effects, so
     * moving the subject read ahead of them cannot change which arm runs.
     */
    private function isPlainTarget(Expr $expr): bool
    {
        if ($expr instanceof Variable) {
            return is_string($expr->name);
        }
        if ($expr instanceof PropertyFetch) {
            return $expr->name instanceof Identifier
                && $expr->var instanceof Variable
                && is_string($expr->var->name);
        }
        if ($expr instanceof ArrayDimFetch) {
            return $this->isPlainDim($expr->dim) && $this->isPlainTarget($expr->var);
        }

        return false;
    }

    private function isPlainDim(?Expr $dim): bool
    {
        return $dim instanceof Expr
            && ($this->isLiteral($dim) || ($dim instanceof Variable && is_string($dim->name)));
    }

    /**
     * A function that returns by reference returns the selected variable from
     * each branch, and `return match` would return a copy instead.
     */
    private function mayReturnByReference(If_ $node): bool
    {
        $scope = ScopeFetcher::fetch($node);
        if ($scope->isInAnonymousFunction()) {
            return true;
        }
        $function = $scope->getFunction();

        return $function !== null && !$function->returnsByReference()->no();
    }

    /**
     * True when == and === agree for this pair: a string subject against a
     * non-numeric string, or an int subject against an int. The subject type
     * must be native, because PHP does not enforce a docblock type.
     */
    private function looseMatchesStrict(Expr $subject, Expr $value): bool
    {
        $subjectType = $this->nodeTypeResolver->getNativeType($subject);
        $valueType = $this->getType($value);

        if ($subjectType->isString()->yes()) {
            $constants = $valueType->getConstantStrings();
            if ($constants === [] || count($constants) !== count($valueType->getFiniteTypes())) {
                return false;
            }
            foreach ($constants as $constant) {
                if (is_numeric($constant->getValue())) {
                    return false;
                }
            }

            return true;
        }

        return $subjectType->isInteger()->yes() && $valueType->isInteger()->yes();
    }
}
