<?php

/**
 * Rector rule to replace == and != with === and !== when one side is a truthy
 * literal and the other side has the same native scalar type, so the strict
 * comparison gives the same result
 *
 * Rector's UseIdenticalOverEqualWithSameTypeRector also rewrites comparisons
 * whose result can change. PHP compares two numeric strings as numbers
 * ("0.00" == "0" is true). A value can be null at runtime even when its
 * inferred type says otherwise, such as a missing key in a literal array, and
 * null == "" or null == 0 is true. Rector's getNativeType() also falls back to
 * PHPDoc types for built-in function calls. This rule reads only PHPStan's
 * native types and requires one side to be a truthy literal: a non-empty
 * non-numeric string, a nonzero number or true. null and false compare unequal
 * to such a literal both loosely and strictly.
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
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\NotEqual;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use Rector\NodeTypeResolver\Node\AttributeKey;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

final class SafeIdenticalOverEqualRector extends AbstractRector
{
    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Use ===/!== over ==/!= when one side is a truthy literal and the other has the same native scalar type',
            [
                new CodeSample(
                    <<<'CODE_SAMPLE'
function check(int $count, string $name): bool
{
    return $count == 1 && $name != 'admin';
}
CODE_SAMPLE
                    ,
                    <<<'CODE_SAMPLE'
function check(int $count, string $name): bool
{
    return $count === 1 && $name !== 'admin';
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
        return [Equal::class, NotEqual::class];
    }

    /**
     * @param Equal|NotEqual $node
     */
    public function refactor(Node $node): ?Node
    {
        // An offset's native type says nothing about the value stored there.
        if ($node->left instanceof ArrayDimFetch || $node->right instanceof ArrayDimFetch) {
            return null;
        }

        $scope = $node->getAttribute(AttributeKey::SCOPE);
        if (!$scope instanceof Scope) {
            return null;
        }

        if (!$this->isSafe($node->left, $node->right, $scope) && !$this->isSafe($node->right, $node->left, $scope)) {
            return null;
        }

        return $node instanceof Equal
            ? new Identical($this->wrapTernary($node->left), $this->wrapTernary($node->right))
            : new NotIdentical($this->wrapTernary($node->left), $this->wrapTernary($node->right));
    }

    private function isSafe(Expr $literal, Expr $other, Scope $scope): bool
    {
        $value = $this->truthyLiteralValue($literal);
        if ($value === null) {
            return false;
        }

        $otherType = $scope->getNativeType($other);

        return match (true) {
            is_string($value) => $otherType->isString()->yes(),
            is_int($value) => $otherType->isInteger()->yes(),
            is_float($value) => $otherType->isFloat()->yes(),
            default => $otherType->isBoolean()->yes(),
        };
    }

    /**
     * Return the value of a truthy scalar literal, or null for anything else.
     */
    private function truthyLiteralValue(Expr $expr): string|int|float|bool|null
    {
        if ($expr instanceof String_) {
            return $expr->value !== '' && !is_numeric($expr->value) ? $expr->value : null;
        }

        if ($expr instanceof Int_ || $expr instanceof Float_) {
            return $expr->value !== 0 && $expr->value !== 0.0 ? $expr->value : null;
        }

        if ($expr instanceof UnaryMinus && ($expr->expr instanceof Int_ || $expr->expr instanceof Float_)) {
            return $expr->expr->value !== 0 && $expr->expr->value !== 0.0 ? -$expr->expr->value : null;
        }

        if ($expr instanceof ConstFetch && $expr->name->toLowerString() === 'true') {
            return true;
        }

        return null;
    }

    private function wrapTernary(Expr $expr): Expr
    {
        if ($expr instanceof Ternary) {
            $expr->setAttribute(AttributeKey::WRAPPED_IN_PARENTHESES, true);
        }

        return $expr;
    }
}
