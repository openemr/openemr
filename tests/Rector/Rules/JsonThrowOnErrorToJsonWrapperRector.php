<?php

/**
 * Rector rule to replace throwing json_encode()/json_decode() calls with the Json wrapper
 *
 * Rewrites only calls that already pass JSON_THROW_ON_ERROR and that the
 * wrapper can express exactly:
 * - json_encode($v, JSON_THROW_ON_ERROR | $f)             → Json::encode($v, $f)
 * - json_decode($s, true, 512, JSON_THROW_ON_ERROR)       → Json::decode($s)
 * - json_decode($s, false, $d, JSON_THROW_ON_ERROR)       → Json::decodeObjects($s, $d)
 *
 * Calls it can't express exactly are left alone: extra decode flags, a non-default
 * encode depth, JSON_PARTIAL_OUTPUT_ON_ERROR, encode flag terms other than PHP's own
 * JSON_* constants, named or unpacked arguments, and
 * decode input not known to be a string (a null there would become a TypeError).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Rector\Rules;

use OpenEMR\Common\Utils\Json;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\BitwiseOr;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\Int_;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

final class JsonThrowOnErrorToJsonWrapperRector extends AbstractRector
{
    private const DEFAULT_DEPTH = 512;

    /**
     * PHP's own json_encode() flags, minus JSON_PARTIAL_OUTPUT_ON_ERROR, which the wrapper drops.
     * Matching by exact name keeps out user constants that alias the partial-output bit.
     */
    private const SUPPORTED_ENCODE_FLAGS = [
        'JSON_FORCE_OBJECT',
        'JSON_HEX_AMP',
        'JSON_HEX_APOS',
        'JSON_HEX_QUOT',
        'JSON_HEX_TAG',
        'JSON_INVALID_UTF8_IGNORE',
        'JSON_INVALID_UTF8_SUBSTITUTE',
        'JSON_NUMERIC_CHECK',
        'JSON_PRESERVE_ZERO_FRACTION',
        'JSON_PRETTY_PRINT',
        'JSON_UNESCAPED_LINE_TERMINATORS',
        'JSON_UNESCAPED_SLASHES',
        'JSON_UNESCAPED_UNICODE',
    ];

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            'Replace json_encode()/json_decode() calls that pass JSON_THROW_ON_ERROR with OpenEMR\Common\Utils\Json',
            [
                new CodeSample(
                    <<<'CODE_SAMPLE'
$text = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
$rows = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
CODE_SAMPLE
                    ,
                    <<<'CODE_SAMPLE'
$text = \OpenEMR\Common\Utils\Json::encode($data, JSON_PRETTY_PRINT);
$rows = \OpenEMR\Common\Utils\Json::decode($text);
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
        return [FuncCall::class];
    }

    /**
     * @param FuncCall $node
     */
    public function refactor(Node $node): ?Node
    {
        if ($node->isFirstClassCallable()) {
            return null;
        }
        $args = $this->positionalArgs($node);
        if ($args === null) {
            return null;
        }
        if ($this->isName($node, 'json_encode')) {
            return $this->refactorEncode($args);
        }
        if ($this->isName($node, 'json_decode')) {
            return $this->refactorDecode($args);
        }
        return null;
    }

    /**
     * @param list<Expr> $args
     */
    private function refactorEncode(array $args): ?StaticCall
    {
        $count = count($args);
        if ($count < 2 || $count > 3) {
            return null;
        }
        if ($count === 3 && !$this->isIntLiteral($args[2], self::DEFAULT_DEPTH)) {
            return null;
        }
        $otherFlags = $this->flagsWithoutThrow($args[1]);
        // Accept only flags the rule can read: a variable could hold JSON_PARTIAL_OUTPUT_ON_ERROR,
        // which the wrapper drops, and a non-int term would become a TypeError in the int parameter.
        if ($otherFlags === null || !$this->areSupportedEncodeFlags($otherFlags)) {
            return null;
        }
        $newArgs = [$args[0]];
        $combined = $this->combine($otherFlags);
        if ($combined instanceof Expr) {
            $newArgs[] = $combined;
        }
        return $this->jsonCall('encode', $newArgs);
    }

    /**
     * @param list<Expr> $args
     */
    private function refactorDecode(array $args): ?StaticCall
    {
        if (count($args) !== 4) {
            return null;
        }
        [$json, $associative, $depth, $flags] = $args;
        if ($this->flagsWithoutThrow($flags) !== []) {
            return null;
        }
        if (!$this->getType($json)->isString()->yes()) {
            return null;
        }
        if ($this->isConst($associative, 'true')) {
            return $this->isIntLiteral($depth, self::DEFAULT_DEPTH) ? $this->jsonCall('decode', [$json]) : null;
        }
        if (!$this->isConst($associative, 'false') && !$this->isConst($associative, 'null')) {
            return null;
        }
        if ($this->isIntLiteral($depth, self::DEFAULT_DEPTH)) {
            return $this->jsonCall('decodeObjects', [$json]);
        }
        return $depth instanceof Int_ && $depth->value >= 1 ? $this->jsonCall('decodeObjects', [$json, $depth]) : null;
    }

    /**
     * @return ?list<Expr> null when a call uses named, unpacked or by-reference arguments
     */
    private function positionalArgs(FuncCall $node): ?array
    {
        $exprs = [];
        foreach ($node->args as $arg) {
            if (!$arg instanceof Arg || $arg->name !== null || $arg->unpack || $arg->byRef) {
                return null;
            }
            $exprs[] = $arg->value;
        }
        return $exprs;
    }

    /**
     * @return ?list<Expr> the other OR'd flag terms, or null when JSON_THROW_ON_ERROR is not one of them
     */
    private function flagsWithoutThrow(Expr $flags): ?array
    {
        $terms = $this->orTerms($flags);
        $others = array_values(array_filter(
            $terms,
            fn (Expr $term): bool => !$this->isThrowFlag($term)
        ));
        return count($others) === count($terms) ? null : $others;
    }

    /**
     * @return list<Expr>
     */
    private function orTerms(Expr $expr): array
    {
        if ($expr instanceof BitwiseOr) {
            return [...$this->orTerms($expr->left), ...$this->orTerms($expr->right)];
        }
        return [$expr];
    }

    /**
     * @param list<Expr> $terms
     */
    private function combine(array $terms): ?Expr
    {
        $combined = null;
        foreach ($terms as $term) {
            $combined = $combined === null ? $term : new BitwiseOr($combined, $term);
        }
        return $combined;
    }

    /**
     * @param list<Expr> $terms
     */
    private function areSupportedEncodeFlags(array $terms): bool
    {
        foreach ($terms as $term) {
            if (!$term instanceof ConstFetch) {
                return false;
            }
            if (!in_array($term->name->toString(), self::SUPPORTED_ENCODE_FLAGS, true)) {
                return false;
            }
        }
        return true;
    }

    private function isThrowFlag(Expr $expr): bool
    {
        return $expr instanceof ConstFetch && $this->isName($expr, 'JSON_THROW_ON_ERROR');
    }

    private function isConst(Expr $expr, string $name): bool
    {
        return $expr instanceof ConstFetch && strtolower($expr->name->toString()) === $name;
    }

    private function isIntLiteral(Expr $expr, int $value): bool
    {
        return $expr instanceof Int_ && $expr->value === $value;
    }

    /**
     * @param list<Expr> $args
     */
    private function jsonCall(string $method, array $args): StaticCall
    {
        return new StaticCall(
            new FullyQualified(Json::class),
            $method,
            array_map(static fn (Expr $expr): Arg => new Arg($expr), $args)
        );
    }
}
