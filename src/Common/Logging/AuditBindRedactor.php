<?php

/**
 * Hide a social security number in an audit comment.
 *
 * A write stores the number encrypted, between markers, so a later reader
 * can tell which value changed. A search stores [redacted]. The statement
 * is still recorded. A statement that does not name ss, ssn, or
 * subscriber_ss is left alone.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging;

use Composer\Pcre\Preg;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;
use Psr\Log\LoggerInterface;

final class AuditBindRedactor
{
    private const START = '{ssn}';
    private const END = '{/ssn}';

    /** Core 9-digit SSN (strict: excludes ZIP+4 like 12345-6789 on non-SSN columns). */
    private const SSN_STRICT_CORE = '(?:\d{3}-\d{2}-\d{4}|\d{3} \d{2} \d{4}|\d{3}\.\d{2}\.\d{4}|\d{9})';

    /** Broad 9-digit SSN shape (allows single separator on sensitive ss/ssn/subscriber_ss columns). */
    private const SSN_CORE = '\d{3}[ .\/\\-]?\d{2}[ .\/\\-]?\d{4}';

    /**
     * @param array<int|string, mixed> $binds
     */
    public static function comment(
        string $statement,
        array $binds,
        ?CryptoInterface $crypto = null,
        ?LoggerInterface $logger = null,
    ): string {
        $tokens = self::tokenizeSql($statement);
        $stripped = self::stripCommentsAndLiterals($tokens);
        if (!self::namesSensitiveColumn($stripped)) {
            return self::withBinds($statement, $binds, static fn (mixed $value, int $index): string => self::quote($value));
        }

        $write = self::isWrite($stripped);
        $sensitive = self::sensitivePositions($tokens);
        $sensitiveBinds = $sensitive['binds'];
        $sensitiveBinds = self::markNamedBinds($binds, $sensitiveBinds, $sensitive['names'], $sensitive['namedOrder']);
        if ($sensitive['names'] !== [] && self::hasCaseDistinctNamedPlaceholders($tokens)) {
            // Two placeholders that differ only by case may be different
            // parameters, and neither named nor positional binds can be matched
            // to them reliably. Redact every bind rather than risk leaving the
            // sensitive one in plain text.
            $index = 0;
            foreach ($binds as $unused) {
                $sensitiveBinds[$index] = true;
                $index++;
            }
        }
        $statement = self::redactTokens($tokens, $write, $crypto, $logger, $sensitive['literals'], $sensitive['numbers']);

        return self::withBinds(
            $statement,
            $binds,
            static function (mixed $value, int $index) use ($write, $crypto, $logger, $sensitiveBinds): string {
                if (!$write) {
                    return "'[redacted]'";
                }
                $text = self::asText($value);
                if ($text === null) {
                    return self::quote($value);
                }
                $isSensitiveBind = isset($sensitiveBinds[$index]);
                if (self::isSsnShape($text, !$isSensitiveBind)) {
                    return self::encrypt($text, $crypto, $logger);
                }

                $scrubbed = self::scrubEmbeddedSsns($text, true, $crypto, $logger, !$isSensitiveBind);
                if ($scrubbed !== $text) {
                    return "'" . $scrubbed . "'";
                }

                if ($isSensitiveBind && trim($text) !== '') {
                    return self::encrypt($text, $crypto, $logger);
                }

                return self::quote($value);
            }
        );
    }

    /**
     * Show marked numbers to a viewer who may read them (admin/super).
     * Anyone else sees [redacted]. Uses a linear strpos() scan (no PCRE
     * backtracking) and shows only values with the audit-ssn: prefix, so
     * reveal() cannot act as a cross-context decryption oracle.
     */
    public static function reveal(string $comment, CryptoInterface $crypto, bool $allowed): string
    {
        $startLen = strlen(self::START);
        $endLen = strlen(self::END);
        $out = '';
        $pos = 0;
        $lastClose = -1;

        while (true) {
            $open = strpos($comment, self::START, $pos);
            if ($open === false) {
                $out .= substr($comment, $pos);
                break;
            }
            if ($lastClose < $open + $startLen) {
                $foundClose = strpos($comment, self::END, $open + $startLen);
                if ($foundClose === false) {
                    $out .= substr($comment, $pos);
                    break;
                }
                $lastClose = $foundClose;
            }
            $close = $lastClose;
            $nextOpen = strpos($comment, self::START, $open + $startLen);
            if ($nextOpen !== false && $nextOpen < $close) {
                $out .= substr($comment, $pos, $nextOpen - $pos);
                $pos = $nextOpen;
                continue;
            }

            $out .= substr($comment, $pos, $open - $pos);
            $payload = substr($comment, $open + $startLen, $close - ($open + $startLen));
            if (!$allowed) {
                $out .= '[redacted]';
            } else {
                try {
                    $decrypted = $crypto->decryptFromDatabase($payload);
                    $prefix = 'audit-ssn:';
                    if ($decrypted !== '' && $decrypted !== $payload && str_starts_with($decrypted, $prefix)) {
                        $out .= substr($decrypted, strlen($prefix));
                    } else {
                        $out .= '[redacted]';
                    }
                } catch (CryptoGenException) {
                    $out .= '[redacted]';
                }
            }
            $pos = $close + $endLen;
        }

        return $out;
    }


    /**
     * True when the statement uses two named placeholders that are equal
     * apart from case, such as :value and :VALUE.
     *
     * @param list<array{type: string, raw: string}> $tokens
     */
    private static function hasCaseDistinctNamedPlaceholders(array $tokens): bool
    {
        $seen = [];
        foreach ($tokens as $token) {
            if ($token['type'] !== 'code') {
                continue;
            }
            if (Preg::matchAll('/(?<!:):([A-Za-z_][A-Za-z0-9_]*)/', $token['raw'], $matches) < 1) {
                continue;
            }
            foreach ($matches[1] as $name) {
                $lower = strtolower($name);
                if (isset($seen[$lower]) && $seen[$lower] !== $name) {
                    return true;
                }
                $seen[$lower] = $name;
            }
        }

        return false;
    }

    /**
     * Mark binds that correspond to named placeholders on a sensitive column.
     *
     * @param array<int|string, mixed> $binds
     * @param array<int, true> $sensitiveBinds
     * @param array<string, true> $sensitiveNames
     * @param list<string> $namedOrder
     * @return array<int, true>
     */
    private static function markNamedBinds(array $binds, array $sensitiveBinds, array $sensitiveNames, array $namedOrder): array
    {
        if ($sensitiveNames === [] || $binds === []) {
            return $sensitiveBinds;
        }
        $index = 0;
        $namedKeys = false;
        $byName = [];
        foreach ($binds as $key => $value) {
            if (is_string($key)) {
                $namedKeys = true;
                // Keep every bind whose key differs only by case or a leading colon.
                $byName[strtolower(ltrim($key, ':'))][] = $index;
            }
            $index++;
        }
        if ($namedKeys) {
            foreach ($sensitiveNames as $name => $_) {
                foreach ($byName[$name] ?? [] as $bindIndex) {
                    $sensitiveBinds[$bindIndex] = true;
                }
            }
            return $sensitiveBinds;
        }
        foreach ($namedOrder as $position => $name) {
            if (isset($sensitiveNames[$name])) {
                $sensitiveBinds[$position] = true;
            }
        }

        return $sensitiveBinds;
    }

    /**
     * @param array<int|string, mixed> $binds
     * @param callable(mixed, int): string $render
     */
    private static function withBinds(string $statement, array $binds, callable $render): string
    {
        if ($binds === []) {
            return $statement;
        }
        $parts = [];
        $index = 0;
        foreach ($binds as $value) {
            $parts[] = $render($value, $index);
            $index++;
        }

        return $statement . ' (' . implode(',', $parts) . ')';
    }

    /**
     * Linear-time SQL tokenizer handling single/double-quoted literals (with
     * backslash escapes and doubled quotes), backtick identifiers, hash/double-dash/block
     * comments, and MySQL/MariaDB executable comments
     * without PCRE stack recursion.
     *
     * @return list<array{type: 'sq'|'dq'|'bt'|'comment'|'code', raw: string}>
     */
    private static function tokenizeSql(string $statement): array
    {
        $len = strlen($statement);
        $i = 0;
        $tokens = [];
        $codeStart = 0;
        $inExecutableComment = false;

        $flushCode = static function (int $end) use (&$tokens, &$codeStart, $statement): void {
            if ($end > $codeStart) {
                $tokens[] = ['type' => 'code', 'raw' => substr($statement, $codeStart, $end - $codeStart)];
            }
        };

        while ($i < $len) {
            $ch = $statement[$i];

            if ($inExecutableComment && $ch === '*' && $i + 1 < $len && $statement[$i + 1] === '/') {
                $flushCode($i);
                $tokens[] = ['type' => 'comment', 'raw' => '*/'];
                $i += 2;
                $codeStart = $i;
                $inExecutableComment = false;
                continue;
            }

            if ($ch === "'" || $ch === '"') {
                $flushCode($i);
                $start = $i;
                $quote = $ch;
                $i++;
                while ($i < $len) {
                    $c = $statement[$i];
                    if ($c === '\\') {
                        $i += ($i + 1 < $len) ? 2 : 1;
                        continue;
                    }
                    if ($c === $quote) {
                        if ($i + 1 < $len && $statement[$i + 1] === $quote) {
                            $i += 2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }
                $tokens[] = [
                    'type' => $quote === "'" ? 'sq' : 'dq',
                    'raw' => substr($statement, $start, $i - $start),
                ];
                $codeStart = $i;
                continue;
            }

            if ($ch === '`') {
                $flushCode($i);
                $start = $i;
                $i++;
                while ($i < $len) {
                    if ($statement[$i] === '`') {
                        if ($i + 1 < $len && $statement[$i + 1] === '`') {
                            $i += 2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }
                $tokens[] = ['type' => 'bt', 'raw' => substr($statement, $start, $i - $start)];
                $codeStart = $i;
                continue;
            }

            if ($ch === '#') {
                $flushCode($i);
                $start = $i;
                $nl = strpos($statement, "\n", $i);
                $i = $nl === false ? $len : $nl;
                $tokens[] = ['type' => 'comment', 'raw' => substr($statement, $start, $i - $start)];
                $codeStart = $i;
                continue;
            }

            if ($ch === '-' && $i + 1 < $len && $statement[$i + 1] === '-') {
                $after = $i + 2 < $len ? $statement[$i + 2] : '';
                if ($after === '' || str_contains(" \t\r\n\f\v", $after)) {
                    $flushCode($i);
                    $start = $i;
                    $nl = strpos($statement, "\n", $i);
                    $i = $nl === false ? $len : $nl;
                    $tokens[] = ['type' => 'comment', 'raw' => substr($statement, $start, $i - $start)];
                    $codeStart = $i;
                    continue;
                }
            }

            if ($ch === '/' && $i + 1 < $len && $statement[$i + 1] === '*') {
                $flushCode($i);
                $start = $i;
                // MySQL and MariaDB executable comments:
                // keep the inner body as SQL tokens so sensitive column names inside are visible.
                $execPrefixEnd = null;
                if ($i + 2 < $len && $statement[$i + 2] === '!') {
                    $execPrefixEnd = $i + 3;
                } elseif ($i + 3 < $len && $statement[$i + 2] === 'M' && $statement[$i + 3] === '!') {
                    $execPrefixEnd = $i + 4;
                }
                if ($execPrefixEnd !== null) {
                    while ($execPrefixEnd < $len && ctype_digit($statement[$execPrefixEnd])) {
                        $execPrefixEnd++;
                    }
                    $tokens[] = ['type' => 'comment', 'raw' => substr($statement, $start, $execPrefixEnd - $start)];
                    $i = $execPrefixEnd;
                    $codeStart = $i;
                    $inExecutableComment = true;
                    continue;
                }

                $close = strpos($statement, '*/', $i + 2);
                $i = $close === false ? $len : $close + 2;
                $tokens[] = ['type' => 'comment', 'raw' => substr($statement, $start, $i - $start)];
                $codeStart = $i;
                continue;
            }

            $i++;
        }

        $flushCode($len);

        return $tokens;
    }

    /**
     * Remove SQL comments and quoted string literals so column-name and
     * write-verb detection cannot be fooled by text inside quotes/comments.
     *
     * @param list<array{type: 'sq'|'dq'|'bt'|'comment'|'code', raw: string}> $tokens
     */
    private static function stripCommentsAndLiterals(array $tokens): string
    {
        $out = '';
        foreach ($tokens as $token) {
            $out .= match ($token['type']) {
                'sq', 'dq' => "''",
                'comment' => ' ',
                'bt', 'code' => $token['raw'],
            };
        }

        return $out;
    }

    private static function namesSensitiveColumn(string $stripped): bool
    {
        return Preg::isMatch('/\b(?:ss|ssn|subscriber_ss)\b/i', $stripped);
    }

    private static function isWrite(string $stripped): bool
    {
        $trimmed = ltrim($stripped);
        $verb = strtolower(strtok($trimmed, " \t\n\r(") ?: '');
        if (in_array($verb, ['insert', 'replace', 'update', 'delete'], true)) {
            return true;
        }
        if ($verb !== 'with') {
            return false;
        }

        $mainVerb = self::mainVerbAfterWith($trimmed);

        return in_array($mainVerb, ['insert', 'replace', 'update', 'delete'], true);
    }

    /**
     * Return the main statement verb following a WITH [RECURSIVE] CTE list.
     */
    private static function mainVerbAfterWith(string $stripped): string
    {
        $len = strlen($stripped);
        $i = 4; // skip leading "WITH"

        $skipWs = static function () use (&$i, $len, $stripped): void {
            while ($i < $len && ctype_space($stripped[$i])) {
                $i++;
            }
        };

        $readIdent = static function () use (&$i, $len, $stripped, $skipWs): string {
            $skipWs();
            if ($i >= $len) {
                return '';
            }
            if ($stripped[$i] === '`') {
                $start = $i;
                $i++;
                while ($i < $len) {
                    if ($stripped[$i] === '`') {
                        if ($i + 1 < $len && $stripped[$i + 1] === '`') {
                            $i += 2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }

                return substr($stripped, $start, $i - $start);
            }
            $start = $i;
            while ($i < $len && (ctype_alnum($stripped[$i]) || $stripped[$i] === '_')) {
                $i++;
            }

            return substr($stripped, $start, $i - $start);
        };

        $skipParens = static function () use (&$i, $len, $stripped, $skipWs): bool {
            $skipWs();
            if ($i >= $len || $stripped[$i] !== '(') {
                return false;
            }
            $depth = 0;
            while ($i < $len) {
                $c = $stripped[$i];
                if ($c === '`') {
                    $i++;
                    while ($i < $len) {
                        if ($stripped[$i] === '`') {
                            if ($i + 1 < $len && $stripped[$i + 1] === '`') {
                                $i += 2;
                                continue;
                            }
                            $i++;
                            break;
                        }
                        $i++;
                    }
                    continue;
                }
                if ($c === '(') {
                    $depth++;
                } elseif ($c === ')') {
                    $depth--;
                    if ($depth === 0) {
                        $i++;

                        return true;
                    }
                }
                $i++;
            }

            return false;
        };

        $first = $readIdent();
        if (strtolower($first) === 'recursive') {
            $readIdent();
        }

        while ($i < $len) {
            $skipWs();
            // Optional CTE column list: cte_name (col1, col2) AS (...)
            if (($stripped[$i] ?? '') === '(') {
                if (!$skipParens()) {
                    return '';
                }
            }
            $asWord = strtolower($readIdent());
            if ($asWord !== 'as') {
                return $asWord;
            }
            if (!$skipParens()) {
                return '';
            }
            $skipWs();
            if (($stripped[$i] ?? '') === ',') {
                $i++;
                $readIdent();
                continue;
            }

            return strtolower($readIdent());
        }

        return '';
    }

    /**
     * Identify positional ? bind indices and literal token indices directly
     * bound to ss/ssn/subscriber_ss in SET/WHERE/IN/INSERT-VALUES clauses.
     *
     * @param list<array{type: 'sq'|'dq'|'bt'|'comment'|'code', raw: string}> $tokens
     * @return array{binds: array<int, true>, literals: array<int, true>, numbers: list<array{tokenIndex: int, start: int, length: int}>, names: array<string, true>, namedOrder: list<string>}
     */
    private static function sensitivePositions(array $tokens): array
    {
        /** @var list<array{kind: 'ident'|'lit'|'num'|'qmark'|'named'|'op'|'sym', text: string, tokenIndex: int, bindIndex: int, start?: int, length?: int}> $items */
        $items = [];
        $bindIndex = 0;

        foreach ($tokens as $tokenIndex => $token) {
            if ($token['type'] === 'comment') {
                continue;
            }
            if ($token['type'] === 'bt') {
                $inner = strlen($token['raw']) >= 2 ? substr($token['raw'], 1, -1) : $token['raw'];
                $items[] = ['kind' => 'ident', 'text' => strtolower($inner), 'tokenIndex' => $tokenIndex, 'bindIndex' => -1];
                continue;
            }
            if ($token['type'] === 'sq' || $token['type'] === 'dq') {
                $items[] = ['kind' => 'lit', 'text' => $token['raw'], 'tokenIndex' => $tokenIndex, 'bindIndex' => -1];
                continue;
            }

            $raw = $token['raw'];
            $len = strlen($raw);
            $i = 0;
            while ($i < $len) {
                $ch = $raw[$i];
                if (in_array($ch, [' ', "\t", "\n", "\r", "\f", "\x0b"], true)) {
                    $i++;
                    continue;
                }
                if ($ch === '?') {
                    $items[] = ['kind' => 'qmark', 'text' => '?', 'tokenIndex' => $tokenIndex, 'bindIndex' => $bindIndex];
                    $bindIndex++;
                    $i++;
                    continue;
                }
                if ($ch === ':' && $i + 1 < $len && Preg::match('/\G[A-Za-z_][A-Za-z0-9_]*/', $raw, $named, 0, $i + 1) === 1) {
                    $items[] = ['kind' => 'named', 'text' => strtolower((string) ($named[0] ?? '')), 'tokenIndex' => $tokenIndex, 'bindIndex' => -1];
                    $i += 1 + strlen((string) ($named[0] ?? ''));
                    continue;
                }
                if (Preg::match('/\G0[xX][0-9A-Fa-f]+/', $raw, $m, 0, $i) === 1 && is_string($m[0] ?? null)) {
                    $items[] = ['kind' => 'num', 'text' => $m[0], 'tokenIndex' => $tokenIndex, 'bindIndex' => -1, 'start' => $i, 'length' => strlen($m[0])];
                    $i += strlen($m[0]);
                    continue;
                }
                if (Preg::match('/\G[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?/', $raw, $m, 0, $i) === 1 && is_string($m[0] ?? null)) {
                    $items[] = ['kind' => 'num', 'text' => $m[0], 'tokenIndex' => $tokenIndex, 'bindIndex' => -1, 'start' => $i, 'length' => strlen($m[0])];
                    $i += strlen($m[0]);
                    continue;
                }
                if (Preg::match('/\G[A-Za-z_][A-Za-z0-9_]*/', $raw, $m, 0, $i) === 1 && is_string($m[0] ?? null)) {
                    $items[] = ['kind' => 'ident', 'text' => strtolower($m[0]), 'tokenIndex' => $tokenIndex, 'bindIndex' => -1];
                    $i += strlen($m[0]);
                    continue;
                }
                if (str_starts_with(substr($raw, $i, 3), '<=>')) {
                    $items[] = ['kind' => 'op', 'text' => '<=>', 'tokenIndex' => $tokenIndex, 'bindIndex' => -1];
                    $i += 3;
                    continue;
                }
                $two = substr($raw, $i, 2);
                if (in_array($two, ['!=', '<>'], true)) {
                    $items[] = ['kind' => 'op', 'text' => $two, 'tokenIndex' => $tokenIndex, 'bindIndex' => -1];
                    $i += 2;
                    continue;
                }
                if ($ch === '=') {
                    $items[] = ['kind' => 'op', 'text' => '=', 'tokenIndex' => $tokenIndex, 'bindIndex' => -1];
                    $i++;
                    continue;
                }
                if (in_array($two, ['<=', '>='], true)) {
                    $items[] = ['kind' => 'op', 'text' => $two, 'tokenIndex' => $tokenIndex, 'bindIndex' => -1];
                    $i += 2;
                    continue;
                }
                if (in_array($ch, ['<', '>'], true)) {
                    $items[] = ['kind' => 'op', 'text' => $ch, 'tokenIndex' => $tokenIndex, 'bindIndex' => -1];
                    $i++;
                    continue;
                }
                $items[] = ['kind' => 'sym', 'text' => $ch, 'tokenIndex' => $tokenIndex, 'bindIndex' => -1];
                $i++;
            }
        }

        /** @var array<int, true> $sensitiveLiterals */
        $sensitiveLiterals = [];
        /** @var list<array{tokenIndex: int, start: int, length: int}> $sensitiveNumbers */
        $sensitiveNumbers = [];
        /** @var array<string, true> $seenNumbers */
        $seenNumbers = [];
        $markLiteral = static function (string $kind, int $tokenIndex, int $start, int $length) use (&$sensitiveLiterals, &$sensitiveNumbers, &$seenNumbers): void {
            if ($kind === 'lit') {
                $sensitiveLiterals[$tokenIndex] = true;
            } elseif ($kind === 'num') {
                $key = $tokenIndex . ':' . $start . ':' . $length;
                if (!isset($seenNumbers[$key])) {
                    $seenNumbers[$key] = true;
                    $sensitiveNumbers[] = ['tokenIndex' => $tokenIndex, 'start' => $start, 'length' => $length];
                }
            }
        };
        /** @var array<string, true> $sensitiveNames */
        $sensitiveNames = [];
        /** @var list<string> $namedOrder */
        $namedOrder = [];
        $namedSeen = [];
        foreach ($items as $namedItem) {
            if ($namedItem['kind'] === 'named' && !isset($namedSeen[$namedItem['text']])) {
                $namedSeen[$namedItem['text']] = true;
                $namedOrder[] = $namedItem['text'];
            }
        }


        $sensitiveCols = ['ss', 'ssn', 'subscriber_ss'];
        /** @var array<int, true> $sensitiveBinds */
        $sensitiveBinds = [];
        $count = count($items);

        for ($i = 0; $i < $count; $i++) {
            $item = $items[$i];

            // Pattern A & B: <sensitive_col> (=|!=|<>|<=>|[NOT] LIKE|REGEXP|RLIKE|[NOT] IN (...)) <value>
            if ($item['kind'] === 'ident' && in_array($item['text'], $sensitiveCols, true)) {
                // The reversed form <value> <op> <sensitive_col>, such as WHERE ? = ss.
                $before = $i - 1;
                if ($before >= 2 && $items[$before]['kind'] === 'sym' && $items[$before]['text'] === '.' && $items[$before - 1]['kind'] === 'ident') {
                    // A qualified column such as p.ss.
                    $before -= 2;
                }
                if ($before >= 1 && !($i + 1 < $count && $items[$i + 1]['kind'] === 'sym' && $items[$i + 1]['text'] === '.')) {
                    $op = $items[$before];
                    $isLike = $op['kind'] === 'ident' && in_array($op['text'], ['like', 'regexp', 'rlike'], true);
                    $isCompare = $op['kind'] === 'op' || $isLike;
                    if ($isLike && $before >= 2 && $items[$before - 1]['text'] === 'not') {
                        $before--;
                    }
                    $prev = $items[$before - 1] ?? null;
                    if ($isCompare && $prev !== null) {
                        if ($prev['kind'] === 'qmark') {
                            $sensitiveBinds[$prev['bindIndex']] = true;
                        } elseif ($prev['kind'] === 'named') {
                            $sensitiveNames[$prev['text']] = true;
                        } elseif ($prev['kind'] === 'lit' || $prev['kind'] === 'num') {
                            $markLiteral($prev['kind'], $prev['tokenIndex'], $prev['start'] ?? 0, $prev['length'] ?? 0);
                        }
                    }
                }
                $next = $i + 1;
                if ($next < $count && $items[$next]['kind'] === 'ident' && $items[$next]['text'] === 'not') {
                    $next++;
                }
                if ($next < $count) {
                    $op = $items[$next];
                    $isCompare = $op['kind'] === 'op'
                        || ($op['kind'] === 'ident' && in_array($op['text'], ['like', 'regexp', 'rlike'], true));
                    if ($isCompare && $next + 1 < $count) {
                        $val = $items[$next + 1];
                        if ($val['kind'] === 'qmark') {
                            $sensitiveBinds[$val['bindIndex']] = true;
                        } elseif ($val['kind'] === 'named') {
                            $sensitiveNames[$val['text']] = true;
                        } elseif ($val['kind'] === 'lit' || $val['kind'] === 'num') {
                            $markLiteral($val['kind'], $val['tokenIndex'], $val['start'] ?? 0, $val['length'] ?? 0);
                        } elseif ($val['kind'] === 'ident' && $val['text'] === 'case') {
                            $caseArms = [false];
                            for ($k = $next + 2; $k < $count; $k++) {
                                if ($items[$k]['kind'] === 'ident' && $items[$k]['text'] === 'case') {
                                    $caseArms[] = false;
                                    continue;
                                }
                                if ($items[$k]['kind'] === 'ident' && $items[$k]['text'] === 'end') {
                                    array_pop($caseArms);
                                    if ($caseArms === []) {
                                        break;
                                    }
                                    continue;
                                }
                                if ($items[$k]['kind'] === 'ident' && ($items[$k]['text'] === 'then' || $items[$k]['text'] === 'else')) {
                                    $caseArms[count($caseArms) - 1] = true;
                                    continue;
                                }
                                if ($items[$k]['kind'] === 'ident' && $items[$k]['text'] === 'when') {
                                    $caseArms[count($caseArms) - 1] = false;
                                    continue;
                                }
                                // A nested CASE inside a WHEN condition does not
                                // produce the sensitive value, so every enclosing
                                // CASE must be in a result arm.
                                if (in_array(false, $caseArms, true)) {
                                    continue;
                                }
                                if ($items[$k]['kind'] === 'qmark') {
                                    $sensitiveBinds[$items[$k]['bindIndex']] = true;
                                } elseif ($items[$k]['kind'] === 'named') {
                                    $sensitiveNames[$items[$k]['text']] = true;
                                } elseif ($items[$k]['kind'] === 'lit' || $items[$k]['kind'] === 'num') {
                                    $markLiteral($items[$k]['kind'], $items[$k]['tokenIndex'], $items[$k]['start'] ?? 0, $items[$k]['length'] ?? 0);
                                }
                            }
                        } elseif (
                            $val['kind'] === 'ident'
                            && (str_starts_with($val['text'], '_') || in_array($val['text'], ['n', 'x', 'binary'], true))
                            && $next + 2 < $count
                            && in_array($items[$next + 2]['kind'], ['lit', 'num', 'qmark', 'named'], true)
                        ) {
                            // A character-set introducer such as _utf8 or N, the X of a hex string, or BINARY, sits between the operator and the literal.
                            if ($items[$next + 2]['kind'] === 'qmark') {
                                $sensitiveBinds[$items[$next + 2]['bindIndex']] = true;
                            } elseif ($items[$next + 2]['kind'] === 'named') {
                                $sensitiveNames[$items[$next + 2]['text']] = true;
                            } else {
                                $markLiteral($items[$next + 2]['kind'], $items[$next + 2]['tokenIndex'], $items[$next + 2]['start'] ?? 0, $items[$next + 2]['length'] ?? 0);
                            }
                        } elseif (
                            $val['kind'] === 'ident'
                            && $val['text'] === 'binary'
                            && $next + 2 < $count
                            && $items[$next + 2]['kind'] === 'ident'
                            && (str_starts_with($items[$next + 2]['text'], '_') || in_array($items[$next + 2]['text'], ['n', 'x'], true))
                            && $next + 3 < $count
                            && $items[$next + 3]['kind'] === 'lit'
                        ) {
                            $markLiteral($items[$next + 3]['kind'], $items[$next + 3]['tokenIndex'], $items[$next + 3]['start'] ?? 0, $items[$next + 3]['length'] ?? 0);
                        } else {
                            $scan = $next + 1;
                            if ($scan < $count && $items[$scan]['kind'] === 'ident' && $scan + 1 < $count && $items[$scan + 1]['text'] === '(') {
                                $scan++;
                            }
                            if ($scan < $count && $items[$scan]['text'] === '(') {
                                $depth = 0;
                                for ($k = $scan; $k < $count; $k++) {
                                    if ($items[$k]['text'] === '(') {
                                        $depth++;
                                    } elseif ($items[$k]['text'] === ')') {
                                        $depth--;
                                        if ($depth <= 0) {
                                            break;
                                        }
                                    } elseif ($items[$k]['kind'] === 'qmark') {
                                        $sensitiveBinds[$items[$k]['bindIndex']] = true;
                                    } elseif ($items[$k]['kind'] === 'named') {
                                        $sensitiveNames[$items[$k]['text']] = true;
                                    } elseif ($items[$k]['kind'] === 'lit' || $items[$k]['kind'] === 'num') {
                                        $markLiteral($items[$k]['kind'], $items[$k]['tokenIndex'], $items[$k]['start'] ?? 0, $items[$k]['length'] ?? 0);
                                    }
                                }
                            }
                        }
                    } elseif ($op['kind'] === 'ident' && $op['text'] === 'between' && $next + 1 < $count) {
                        $seenAnd = false;
                        $betweenDepth = 0;
                        for ($k = $next + 1; $k < $count; $k++) {
                            if ($items[$k]['text'] === '(') {
                                $betweenDepth++;
                            } elseif ($items[$k]['text'] === ')') {
                                $betweenDepth--;
                                if ($betweenDepth < 0) {
                                    break;
                                }
                            }
                            if ($betweenDepth === 0 && $items[$k]['kind'] === 'ident' && $items[$k]['text'] === 'and') {
                                if ($seenAnd) {
                                    break;
                                }
                                $seenAnd = true;
                                continue;
                            }
                            if ($betweenDepth === 0 && $seenAnd && $items[$k]['kind'] === 'ident' && in_array($items[$k]['text'], ['or', 'order', 'limit', 'group'], true)) {
                                break;
                            }
                            if ($items[$k]['kind'] === 'qmark') {
                                $sensitiveBinds[$items[$k]['bindIndex']] = true;
                            } elseif ($items[$k]['kind'] === 'named') {
                                $sensitiveNames[$items[$k]['text']] = true;
                            } elseif ($items[$k]['kind'] === 'lit' || $items[$k]['kind'] === 'num') {
                                $markLiteral($items[$k]['kind'], $items[$k]['tokenIndex'], $items[$k]['start'] ?? 0, $items[$k]['length'] ?? 0);
                            }
                            if ($betweenDepth === 0 && ($items[$k]['text'] === ';' || $items[$k]['text'] === ',')) {
                                break;
                            }
                            if ($betweenDepth === 0 && $items[$k]['kind'] === 'ident' && in_array($items[$k]['text'], ['having', 'where', 'set', 'union', 'on'], true)) {
                                break;
                            }
                        }
                    } elseif ($op['kind'] === 'ident' && $op['text'] === 'in' && $next + 1 < $count && $items[$next + 1]['text'] === '(') {
                        $depth = 0;
                        for ($k = $next + 1; $k < $count; $k++) {
                            if ($items[$k]['text'] === '(') {
                                $depth++;
                            } elseif ($items[$k]['text'] === ')') {
                                $depth--;
                                if ($depth <= 0) {
                                    break;
                                }
                            } elseif ($depth >= 1) {
                                if ($items[$k]['kind'] === 'qmark') {
                                    $sensitiveBinds[$items[$k]['bindIndex']] = true;
                                } elseif ($items[$k]['kind'] === 'named') {
                                    $sensitiveNames[$items[$k]['text']] = true;
                                } elseif ($items[$k]['kind'] === 'lit' || $items[$k]['kind'] === 'num') {
                                    $markLiteral($items[$k]['kind'], $items[$k]['tokenIndex'], $items[$k]['start'] ?? 0, $items[$k]['length'] ?? 0);
                                }
                            }
                        }
                    }
                }
            }

            // Pattern C: INSERT/REPLACE [INTO] tbl (col1, ss, ...) VALUES (?, ?, ...)
            if ($item['kind'] === 'ident' && in_array($item['text'], ['insert', 'replace'], true)) {
                if ($i + 1 < $count && $items[$i + 1]['text'] === '(') {
                    continue;
                }
                $k = $i + 1;
                while ($k < $count && $items[$k]['text'] !== '(' && $items[$k]['text'] !== 'values' && $items[$k]['text'] !== 'set' && $items[$k]['text'] !== ';') {
                    $k++;
                }
                if ($k >= $count || $items[$k]['text'] !== '(') {
                    continue;
                }
                /** @var array<int, true> $colSlots */
                $colSlots = [];
                $slot = 0;
                $k++;
                while ($k < $count && $items[$k]['text'] !== ')') {
                    if ($items[$k]['text'] === ',') {
                        $slot++;
                    } elseif ($items[$k]['kind'] === 'ident' && in_array($items[$k]['text'], $sensitiveCols, true)) {
                        $colSlots[$slot] = true;
                    }
                    $k++;
                }
                if ($colSlots === []) {
                    continue;
                }
                $insertSelect = false;
                while ($k < $count && ($items[$k]['kind'] !== 'ident' || !in_array($items[$k]['text'], ['values', 'value', 'select'], true))) {
                    if ($items[$k]['text'] === ';') {
                        break;
                    }
                    $k++;
                }
                if ($k >= $count || $items[$k]['text'] === ';') {
                    continue;
                }
                if ($items[$k]['text'] === 'select') {
                    $insertSelect = true;
                }
                $k++;
                if ($insertSelect) {
                    $valSlot = 0;
                    $depth = 0;
                    $sawStar = false;
                    $inSelectList = true;
                    while ($k < $count && $items[$k]['text'] !== ';') {
                        $current = $items[$k];
                        if ($depth === 0 && $current['kind'] === 'ident') {
                            $word = $current['text'];
                            $following = $k + 1 < $count ? $items[$k + 1]['text'] : '';
                            if ($word === 'returning' || ($word === 'on' && $following === 'duplicate')) {
                                break;
                            }
                            if ($word === 'union') {
                                $valSlot = 0;
                                $sawStar = false;
                                $inSelectList = true;
                                $k++;
                                while ($k < $count) {
                                    $unionPart = $items[$k];
                                    $skipPart = $unionPart['text'] === '('
                                        || ($unionPart['kind'] === 'ident' && in_array($unionPart['text'], ['all', 'distinct'], true));
                                    if (!$skipPart) {
                                        break;
                                    }
                                    $k++;
                                }
                                if ($k < $count && $items[$k]['kind'] === 'ident' && $items[$k]['text'] === 'select') {
                                    $k++;
                                }
                                continue;
                            }
                            if (in_array($word, ['from', 'where', 'order', 'limit', 'having', 'group'], true)) {
                                $inSelectList = false;
                            }
                        }
                        if ($current['text'] === '(') {
                            $depth++;
                        } elseif ($current['text'] === ')') {
                            if ($depth > 0) {
                                $depth--;
                            }
                        } elseif ($inSelectList) {
                            if ($depth === 0 && $current['text'] === ',') {
                                $valSlot++;
                            } elseif ($depth === 0 && $current['text'] === '*') {
                                $prev = $items[$k - 1];
                                if ($prev['text'] === ',' || $prev['text'] === '.' || ($prev['kind'] === 'ident' && in_array($prev['text'], ['select', 'distinct', 'all'], true))) {
                                    $sawStar = true;
                                }
                            } elseif (isset($colSlots[$valSlot]) || $sawStar) {
                                if ($current['kind'] === 'qmark') {
                                    $sensitiveBinds[$current['bindIndex']] = true;
                                } elseif ($current['kind'] === 'named') {
                                    $sensitiveNames[$current['text']] = true;
                                } elseif ($current['kind'] === 'lit' || $current['kind'] === 'num') {
                                    $markLiteral($current['kind'], $current['tokenIndex'], $current['start'] ?? 0, $current['length'] ?? 0);
                                }
                            }
                        }
                        $k++;
                    }
                    continue;
                }
                while ($k < $count && $items[$k]['text'] !== ';') {
                    if ($items[$k]['text'] === '(') {
                        $depth = 1;
                        $valSlot = 0;
                        $k++;
                        while ($k < $count && $depth > 0) {
                            if ($items[$k]['text'] === '(') {
                                $depth++;
                            } elseif ($items[$k]['text'] === ')') {
                                $depth--;
                            } elseif ($depth === 1 && $items[$k]['text'] === ',') {
                                $valSlot++;
                            } elseif (isset($colSlots[$valSlot])) {
                                if ($items[$k]['kind'] === 'qmark') {
                                    $sensitiveBinds[$items[$k]['bindIndex']] = true;
                                } elseif ($items[$k]['kind'] === 'named') {
                                    $sensitiveNames[$items[$k]['text']] = true;
                                } elseif ($items[$k]['kind'] === 'lit' || $items[$k]['kind'] === 'num') {
                                    $markLiteral($items[$k]['kind'], $items[$k]['tokenIndex'], $items[$k]['start'] ?? 0, $items[$k]['length'] ?? 0);
                                }
                            }
                            $k++;
                        }
                        continue;
                    }
                    if ($items[$k]['kind'] === 'ident' && in_array($items[$k]['text'], ['on', 'returning'], true)) {
                        break;
                    }
                    $k++;
                }
            }
        }

        return ['binds' => $sensitiveBinds, 'literals' => $sensitiveLiterals, 'numbers' => $sensitiveNumbers, 'names' => $sensitiveNames, 'namedOrder' => $namedOrder];
    }

    /**
     * @param list<array{type: 'sq'|'dq'|'bt'|'comment'|'code', raw: string}> $tokens
     * @param array<int, true> $sensitiveLiterals
     * @param list<array{tokenIndex: int, start: int, length: int}> $sensitiveNumbers
     */
    private static function redactTokens(
        array $tokens,
        bool $write,
        ?CryptoInterface $crypto,
        ?LoggerInterface $logger,
        array $sensitiveLiterals,
        array $sensitiveNumbers = [],
    ): string {
        $out = '';
        foreach ($tokens as $tokenIndex => $token) {
            if ($token['type'] === 'comment' || $token['type'] === 'bt') {
                $out .= $token['raw'];
                continue;
            }
            if ($token['type'] === 'sq' || $token['type'] === 'dq') {
                $raw = $token['raw'];
                $quote = $raw[0];
                $closed = strlen($raw) >= 2 && str_ends_with($raw, $quote);
                $body = $closed ? substr($raw, 1, -1) : substr($raw, 1);
                $suffix = $closed ? $quote : '';

                $isSensitiveLit = isset($sensitiveLiterals[$tokenIndex]);
                if (self::isSsnShape($body, !$isSensitiveLit)) {
                    $replacement = !$write
                        ? '[redacted]'
                        : self::encryptToken($body, $crypto, $logger);
                    $out .= $quote . $replacement . $suffix;
                    continue;
                }

                $scrubbed = self::scrubEmbeddedSsns($body, $write, $crypto, $logger, !$isSensitiveLit);
                if ($scrubbed !== $body) {
                    $out .= $quote . $scrubbed . $suffix;
                    continue;
                }

                if ($isSensitiveLit && trim($body) !== '') {
                    $replacement = !$write
                        ? '[redacted]'
                        : self::encryptToken($body, $crypto, $logger);
                    $out .= $quote . $replacement . $suffix;
                    continue;
                }

                $out .= $raw;
                continue;
            }

            $rawCode = $token['raw'];
            $spans = [];
            foreach ($sensitiveNumbers as $span) {
                if ($span['tokenIndex'] === $tokenIndex) {
                    $spans[] = $span;
                }
            }
            usort($spans, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
            $parts = [];
            $cursor = 0;
            $held = [];
            foreach ($spans as $index => $span) {
                if ($span['start'] < $cursor) {
                    continue;
                }
                $parts[] = substr($rawCode, $cursor, $span['start'] - $cursor);
                $number = substr($rawCode, $span['start'], $span['length']);
                $replacement = !$write ? "'[redacted]'" : self::encrypt($number, $crypto, $logger);
                $marker = "\x1e" . $index . "\x1e";
                $held[$marker] = $replacement;
                $parts[] = $marker;
                $cursor = $span['start'] + $span['length'];
            }
            $parts[] = substr($rawCode, $cursor);
            $rawCode = implode('', $parts);
            $fallback = Preg::replaceCallbackStrictGroups(
                '/(?<![\w.])(\d{9})(?![\w.])/',
                /**
                 * @param array<int|string, string> $match
                 */
                static function (array $match) use ($write, $crypto, $logger): string {
                    if (!self::isSsnShape($match[1])) {
                        return $match[0];
                    }
                    if (!$write) {
                        return "'[redacted]'";
                    }

                    return self::encrypt($match[1], $crypto, $logger);
                },
                $rawCode
            );
            if ($held !== []) {
                $fallback = strtr($fallback, $held);
            }
            $out .= $fallback;
        }

        return $out;
    }

    /**
     * Match only the 9-digit core via PCRE and expand over adjacent {ssn}/{/ssn}
     * markers in linear PHP loops so repeated marker prefixes cannot exhaust
     * PCRE2 JIT stack or trigger quadratic backtracking.
     */
    private static function scrubEmbeddedSsns(
        string $text,
        bool $write,
        ?CryptoInterface $crypto,
        ?LoggerInterface $logger,
        bool $strict = false,
    ): string {
        $core = $strict ? self::SSN_STRICT_CORE : self::SSN_CORE;
        if (Preg::matchAllWithOffsets('/(?<!\d)(' . $core . ')(?!\d)/', $text, $matches) < 1) {
            return $text;
        }

        $len = strlen($text);
        $startLen = strlen(self::START);
        $endLen = strlen(self::END);
        $out = '';
        $cursor = 0;

        foreach ($matches[1] as $hit) {
            $digits = $hit[0];
            $offset = $hit[1];
            if (!is_string($digits) || $offset < $cursor) {
                continue;
            }

            $spanStart = $offset;
            while ($spanStart > $cursor) {
                $probe = $spanStart;
                while ($probe > $cursor && in_array($text[$probe - 1], [' ', "\t", "\n", "\r", "\f", "\x0b"], true)) {
                    $probe--;
                }
                if ($probe >= $cursor + $startLen && substr($text, $probe - $startLen, $startLen) === self::START) {
                    $spanStart = $probe - $startLen;
                    continue;
                }
                break;
            }

            $spanEnd = $offset + strlen($digits);
            while ($spanEnd < $len) {
                $probe = $spanEnd;
                while ($probe < $len && in_array($text[$probe], [' ', "\t", "\n", "\r", "\f", "\x0b"], true)) {
                    $probe++;
                }
                if ($probe + $endLen <= $len && substr($text, $probe, $endLen) === self::END) {
                    $spanEnd = $probe + $endLen;
                    continue;
                }
                break;
            }

            $out .= substr($text, $cursor, $spanStart - $cursor);
            $out .= !$write ? '[redacted]' : self::encryptToken($digits, $crypto, $logger);
            $cursor = $spanEnd;
        }

        return $out . substr($text, $cursor);
    }

    private static function encrypt(string $plain, ?CryptoInterface $crypto, ?LoggerInterface $logger): string
    {
        return "'" . self::encryptToken($plain, $crypto, $logger) . "'";
    }

    private static function encryptToken(string $plain, ?CryptoInterface $crypto, ?LoggerInterface $logger): string
    {
        $plain = self::ssnText($plain);
        if ($crypto === null || $plain === '') {
            return '[redacted]';
        }
        $payload = 'audit-ssn:' . $plain;
        try {
            $cipher = $crypto->encryptForDatabase($payload);
        } catch (CryptoGenException $cryptoGenException) {
            $logger?->error('Could not encrypt a social security number for the audit comment', [
                'exception' => $cryptoGenException,
            ]);

            return '[redacted]';
        }
        if (in_array($cipher, ['', $plain, $payload], true)) {
            $logger?->error('Could not encrypt a social security number for the audit comment');

            return '[redacted]';
        }

        return self::START . $cipher . self::END;
    }

    private static function isSsnShape(string $value, bool $strict = false): bool
    {
        $core = $strict ? self::SSN_STRICT_CORE : self::SSN_CORE;

        return Preg::isMatch('/\A' . $core . '\z/', self::ssnText($value));
    }

    /** The digits inside any number of outer marker pairs, or the text itself. */
    private static function ssnText(string $value): string
    {
        $start = 0;
        $end = strlen($value);
        $trim = static function () use ($value, &$start, &$end): void {
            while ($start < $end && str_contains(" \t\n\r\0\x0b", $value[$start])) {
                $start++;
            }
            while ($end > $start && str_contains(" \t\n\r\0\x0b", $value[$end - 1])) {
                $end--;
            }
        };
        $trim();
        $startLen = strlen(self::START);
        $endLen = strlen(self::END);
        while ($end - $start >= $startLen + $endLen && substr($value, $start, $startLen) === self::START && substr($value, $end - $endLen, $endLen) === self::END) {
            $start += $startLen;
            $end -= $endLen;
            $trim();
        }

        return substr($value, $start, $end - $start);
    }

    private static function asText(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return sprintf('%d', $value);
        }
        if (is_float($value)) {
            return sprintf('%s', $value);
        }
        if ($value instanceof \Stringable) {
            return $value->__toString();
        }

        return null;
    }

    private static function quote(mixed $value): string
    {
        if (is_string($value)) {
            $text = $value;
        } elseif (is_int($value) || is_float($value)) {
            $text = sprintf('%s', $value);
        } elseif ($value === null) {
            $text = '';
        } elseif (is_bool($value)) {
            $text = $value ? '1' : '';
        } elseif ($value instanceof \Stringable) {
            $text = $value->__toString();
        } else {
            $text = get_debug_type($value);
        }

        return "'" . $text . "'";
    }
}
