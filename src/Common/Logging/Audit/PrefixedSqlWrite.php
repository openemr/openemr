<?php

/**
 * Finds the write operation in a SQL statement that starts with a comment or a WITH clause.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

/**
 * A SQL write whose verb is not the first word of the statement, because
 * comments ("-- note", "# note", block comments) or a WITH clause come first.
 *
 * Only WITH ... UPDATE|DELETE|INSERT|REPLACE and commented writes are
 * recognized. Anything else, including reads and statements this limited
 * scan cannot follow, yields null so the caller keeps its usual handling.
 */
final readonly class PrefixedSqlWrite
{
    private const string WHITESPACE = " \t\n\r\f\x0b";

    private const string WORD = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_$';

    private const array WRITE_VERBS = ['update', 'insert', 'delete', 'replace'];

    private function __construct(
        public string $verb,
        public string $statement,
    ) {
    }

    /**
     * Returns the write verb and the statement from that verb on, or null.
     * The caller checks for an unprefixed verb first.
     */
    public static function find(string $sql): ?self
    {
        $offset = self::skipTrivia($sql, 0);
        $word = self::wordAt($sql, $offset);

        $afterWith = $word === 'with';
        if ($afterWith) {
            $offset = self::skipWithClause($sql, $offset + 4);
            $word = self::wordAt($sql, $offset);
        }

        if (!in_array($word, self::WRITE_VERBS, true)) {
            return null;
        }

        // "INSERT(" and "REPLACE(" after a CTE are not write statements.
        if (
            $afterWith
            && in_array($word, ['insert', 'replace'], true)
            && ($sql[self::skipTrivia($sql, $offset + strlen($word))] ?? '') === '('
        ) {
            return null;
        }

        return new self($word, substr($sql, $offset));
    }

    /**
     * Moves past whitespace and ordinary comments. An unterminated comment
     * consumes the rest of the input. Executable MySQL and MariaDB comments
     * hold SQL the server may run, so the scan stops in front of them.
     */
    private static function skipTrivia(string $sql, int $offset): int
    {
        $length = strlen($sql);
        while ($offset < $length) {
            $offset += strspn($sql, self::WHITESPACE, $offset);
            $pair = substr($sql, $offset, 2);

            if (str_starts_with($pair, '#') || ($pair === '--' && self::startsDashComment($sql, $offset))) {
                $end = strpos($sql, "\n", $offset);
                $offset = $end === false ? $length : $end + 1;
            } elseif ($pair === '/*' && !self::isExecutableComment($sql, $offset)) {
                $end = strpos($sql, '*/', $offset + 2);
                $offset = $end === false ? $length : $end + 2;
            } else {
                break;
            }
        }
        return $offset;
    }

    /**
     * MySQL needs whitespace or a control character after "--".
     */
    private static function startsDashComment(string $sql, int $offset): bool
    {
        $next = $sql[$offset + 2] ?? ' ';
        return ord($next) <= 0x20 || $next === "\x7f";
    }

    private static function startsExecutableComment(string $sql, int $offset): bool
    {
        return substr($sql, $offset, 2) === '/*' && self::isExecutableComment($sql, $offset);
    }

    private static function isExecutableComment(string $sql, int $offset): bool
    {
        return substr($sql, $offset + 2, 1) === '!' || substr($sql, $offset + 2, 2) === 'M!';
    }

    private static function wordAt(string $sql, int $offset): string
    {
        return strtolower(substr($sql, $offset, strspn($sql, self::WORD, $offset)));
    }

    /**
     * Returns the offset of the first token after the list of CTEs. Each CTE
     * ends with a parenthesized body, and commas separate CTEs. Returns the
     * input length when the list cannot be followed.
     */
    private static function skipWithClause(string $sql, int $offset): int
    {
        $length = strlen($sql);
        while (true) {
            $close = self::findCteClose($sql, $offset);
            if ($close === null) {
                return $length;
            }
            $offset = self::skipTrivia($sql, $close + 1);
            if (($sql[$offset] ?? '') !== ',') {
                return $offset;
            }
            $offset++;
        }
    }

    /**
     * Finds the ")" that ends one CTE definition. A parenthesized column list
     * before AS is skipped.
     */
    private static function findCteClose(string $sql, int $offset): ?int
    {
        $length = strlen($sql);
        while ($offset < $length) {
            $offset = self::skipTrivia($sql, $offset);
            if ($offset >= $length) {
                return null;
            }
            if (self::startsExecutableComment($sql, $offset)) {
                return null;
            }
            $char = $sql[$offset];
            if ($char === '(') {
                $close = self::findClose($sql, $offset);
                if ($close === null) {
                    return null;
                }
                $next = self::skipTrivia($sql, $close + 1);
                if (self::wordAt($sql, $next) !== 'as') {
                    return $close;
                }
                // The group just closed was a column list; the body follows AS.
                $offset = self::skipTrivia($sql, $next + 2);
                return ($sql[$offset] ?? '') === '(' ? self::findClose($sql, $offset) : null;
            }
            if ($char === ')') {
                return null;
            }
            if (in_array($char, ["'", '"', '`'], true)) {
                $after = self::skipQuoted($sql, $offset);
                if ($after === null) {
                    return null;
                }
                $offset = $after;
                continue;
            }
            $offset++;
        }
        return null;
    }

    /**
     * Returns the offset of the ")" matching the "(" at $open.
     */
    private static function findClose(string $sql, int $open): ?int
    {
        $length = strlen($sql);
        $depth = 0;
        $offset = $open;
        while ($offset < $length) {
            $char = $sql[$offset];
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    return $offset;
                }
            } elseif (in_array($char, ["'", '"', '`'], true)) {
                $after = self::skipQuoted($sql, $offset);
                if ($after === null) {
                    return null;
                }
                $offset = $after;
                continue;
            } elseif (in_array($char, ['#', '-', '/'], true)) {
                $after = self::skipTrivia($sql, $offset);
                if ($after !== $offset) {
                    $offset = $after;
                    continue;
                }
                // skipTrivia() stops in front of an executable comment. Its text
                // is not SQL the server necessarily runs, so do not scan it.
                if (self::startsExecutableComment($sql, $offset)) {
                    return null;
                }
            }
            $offset++;
        }
        return null;
    }

    /**
     * Returns the offset just past a quoted string or identifier.
     */
    private static function skipQuoted(string $sql, int $offset): ?int
    {
        $quote = $sql[$offset];
        $stops = $quote === '`' ? $quote : $quote . '\\';
        $offset++;
        $length = strlen($sql);
        while ($offset < $length) {
            $offset += strcspn($sql, $stops, $offset);
            if ($offset >= $length) {
                return null;
            }
            if ($sql[$offset] === '\\' || ($sql[$offset + 1] ?? '') === $quote) {
                $offset += 2;
                continue;
            }
            return $offset + 1;
        }
        return null;
    }
}
