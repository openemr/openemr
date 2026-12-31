<?php

/**
 * Flags query-string parameters assembled by concatenation or interpolation
 *
 * A parameter is hand-built when a literal ending in `?key=` or `&key=` is
 * joined directly to a runtime value, or when the key itself is a runtime
 * value between a separator and '='.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;

/**
 * @implements Rule<Expr>
 */
final class HandBuiltQueryStringRule implements Rule
{
    public function getNodeType(): string
    {
        return Expr::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $sites = match (true) {
            $node instanceof Concat => $this->concatSites($node),
            $node instanceof InterpolatedString => $this->interpolatedSites($node),
            default => [],
        };

        $errors = [];
        foreach ($sites as [$key, $value]) {
            $errors[] = HandBuiltQueryString::error($key, $value->getStartLine());
        }
        return $errors;
    }

    /**
     * Checks only the groups of adjacent leaves that this node joins. Each group
     * is joined by exactly one Concat node, however the chain is parenthesized,
     * so every site is reported once.
     *
     * @return list<array{string, Expr}>
     */
    private function concatSites(Concat $node): array
    {
        $left = $this->leaves($node->left);
        $right = $this->leaves($node->right);
        $before = $left[count($left) - 1];
        $after = $right[0];

        // 'x.php?id=' . $id
        $beforeText = $this->trailingText($before);
        $key = $beforeText === null ? null : HandBuiltQueryString::keyBeforeValue($beforeText);
        if ($key !== null && !$after instanceof String_) {
            return [[$key, $after]];
        }

        return [
            ...$this->siteInThree($left[count($left) - 2] ?? null, $before, $after),
            ...$this->siteInThree($before, $after, $right[1] ?? null),
        ];
    }

    /**
     * A site that takes three adjacent leaves to recognize.
     *
     * @return list<array{string, Expr}>
     */
    private function siteInThree(?Expr $first, Expr $middle, ?Expr $last): array
    {
        if ($first === null || $last === null) {
            return [];
        }
        $firstText = $this->trailingText($first);
        $afterSeparator = $firstText !== null && HandBuiltQueryString::endsWithSeparator($firstText);

        // $url . 'id=' . $id, where $url may already end in '&'. A SQL-quoted value
        // ($where . 'name=' . $db->Quote($name)) is a SQL condition, not a query.
        if ($middle instanceof String_) {
            $key = $firstText === null || $afterSeparator ? HandBuiltQueryString::bareKey($middle->value) : null;
            return $key === null || $last instanceof String_ || $this->isSqlQuoted($last) ? [] : [[$key, $last]];
        }

        // '&' . $name . '=' . $value
        $lastText = $this->leadingText($last);
        return $afterSeparator && $lastText !== null && str_starts_with($lastText, '=')
            ? [[HandBuiltQueryString::DYNAMIC_KEY, $middle]]
            : [];
    }

    /**
     * @return list<array{string, Expr}>
     */
    private function interpolatedSites(InterpolatedString $node): array
    {
        $sites = [];
        $parts = array_values($node->parts);
        foreach ($parts as $index => $part) {
            $previous = $parts[$index - 1] ?? null;
            if (!$part instanceof Expr || !$previous instanceof InterpolatedStringPart) {
                continue;
            }
            $key = HandBuiltQueryString::keyBeforeValue($previous->value);
            if ($key !== null) {
                $sites[] = [$key, $part];
                continue;
            }
            $next = $parts[$index + 1] ?? null;
            if (
                HandBuiltQueryString::endsWithSeparator($previous->value)
                && $next instanceof InterpolatedStringPart
                && str_starts_with($next->value, '=')
            ) {
                $sites[] = [HandBuiltQueryString::DYNAMIC_KEY, $part];
            }
        }
        return $sites;
    }

    /**
     * ADODB's Quote() and qstr() wrap a value for a SQL literal.
     */
    private function isSqlQuoted(Expr $expr): bool
    {
        return $expr instanceof MethodCall
            && $expr->name instanceof Identifier
            && in_array($expr->name->toLowerString(), ['quote', 'qstr'], true);
    }

    /**
     * @return non-empty-list<Expr>
     */
    private function leaves(Expr $expr): array
    {
        if (!$expr instanceof Concat) {
            return [$expr];
        }
        return [...$this->leaves($expr->left), ...$this->leaves($expr->right)];
    }

    /**
     * The literal text at the end of $expr, when it ends in literal text.
     */
    private function trailingText(Expr $expr): ?string
    {
        $parts = $expr instanceof InterpolatedString ? $expr->parts : [$expr];
        return $this->partText(end($parts));
    }

    /**
     * The literal text at the start of $expr, when it starts with literal text.
     */
    private function leadingText(Expr $expr): ?string
    {
        $parts = $expr instanceof InterpolatedString ? $expr->parts : [$expr];
        return $this->partText(reset($parts));
    }

    private function partText(Node|false $part): ?string
    {
        return $part instanceof String_ || $part instanceof InterpolatedStringPart ? $part->value : null;
    }
}
