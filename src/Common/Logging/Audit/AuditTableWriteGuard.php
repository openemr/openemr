<?php

/**
 * Stops the application from changing or deleting audit rows.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use Composer\Pcre\Preg;
use OpenEMR\Common\Logging\Audit\AuditLogGrantPlan;

final class AuditTableWriteGuard
{
    /** @var list<string> */
    private const array TABLES = [
        'log',
        'log_comment_encrypt',
        'log_chain_anchor',
    ];

    public static function rejects(string $sql): bool
    {
        $statement = self::expandReplaceModifiers(
            self::expandUpdateModifiers(self::trimMysqlSpace(self::withoutSqlComments($sql)))
        );
        if (self::upsertsGuardedTable($statement)) {
            return true;
        }
        if (Preg::match('/^drop\s+(?:database|schema)\b/i', $statement) === 1) {
            return true;
        }
        if (self::dropsAuditTrigger($statement)) {
            return true;
        }
        if (self::replacesAuditTable($statement) || self::replacesAuditTrigger($statement)) {
            return true;
        }
        if (self::loadsAuditTable($statement)) {
            return true;
        }
        // MariaDB ANALYZE DELETE and ANALYZE UPDATE run the write.
        if (Preg::match('/^analyze\b/i', $statement) === 1) {
            $rest = Preg::replace('/^analyze(?:\s+format\s*=\s*json)?\s+/i', '', $statement, 1);
            if (Preg::match('/^(?:delete|update|replace|insert)\b/i', $rest) === 1) {
                return self::rejects($rest);
            }
        }
        if (!self::startsWithMutation($statement) && !self::commonTableExpressionMutates($statement)) {
            return false;
        }

        if (self::dropTargetsGuardedTable($statement) || self::renameTargetsGuardedTable($statement)) {
            return true;
        }

        $visible = self::withoutParentheses(
            self::withoutStringLiterals(self::unwrapIdentifierParentheses($statement))
        );
        foreach (self::TABLES as $table) {
            $pattern = '/(?:\b(?:from|update|into|table|straight_join|join|truncate|replace|using|oj)(?:\s+if\s+exists)?\s*|,\s*)'
                . '(?:(?:`(?:[^`]|``)+`|[A-Za-z0-9_$\x80-\xFF]+)\s*\.\s*)?`?'
                . preg_quote($table, '/') . '`?(?![\w$])/i';
            if (Preg::match($pattern, $visible) === 1) {
                return true;
            }
        }

        return false;
    }


    /**
     * The triggers named in AuditLogGrantPlan. Dropping one of them removes the guard.
     */
    private static function dropsAuditTrigger(string $statement): bool
    {
        if (Preg::match('/^drop\s+trigger\s*(?:if\s+exists\s*)?(?:(?:`(?:[^`]|``)+`|[A-Za-z0-9_$\x80-\xFF]+)\s*\.\s*)?`?([A-Za-z0-9_]+)`?/i', $statement, $match) !== 1) {
            return false;
        }
        $name = strtolower((string) ($match[1] ?? ''));
        foreach (AuditLogGrantPlan::triggerStatements() as $create) {
            if (Preg::match('/CREATE TRIGGER `([^`]+)`/', $create, $created) !== 1) {
                continue;
            }
            if (strtolower((string) ($created[1] ?? '')) === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * UPDATE IGNORE and UPDATE LOW_PRIORITY still name the table after the modifier.
     */
    private static function expandUpdateModifiers(string $statement): string
    {
        return Preg::replace(
            '/\bupdate(?:\s+(?:low_priority|ignore))+\b\s*/i',
            'update ',
            $statement
        );
    }

    /**
     * REPLACE [LOW_PRIORITY | DELAYED] [INTO] still names the table.
     * INTO is optional, and a replacement of another table stays allowed.
     */
    private static function expandReplaceModifiers(string $statement): string
    {
        return Preg::replace(
            '/^replace(?:\s+(?:low_priority|delayed))*\b\s*(?:into\s*)?/i',
            'replace into ',
            $statement,
        );
    }

    /**
     * INSERT ... ON DUPLICATE KEY UPDATE changes an existing row.
     * A plain insert still appends. INTO is optional.
     */
    private static function upsertsGuardedTable(string $statement): bool
    {
        if (Preg::match('/^insert\b/i', $statement) !== 1) {
            return false;
        }
        if (Preg::match('/\bon\s+duplicate\s+key\s+update\b/i', self::withoutStringLiterals($statement)) !== 1) {
            return false;
        }
        if (Preg::match(
            '/^insert(?:\s+(?:low_priority|delayed|high_priority|ignore))*\s*(?:into\s*)?'
            . '((?:(?:`(?:[^`]|``)+`|[A-Za-z0-9_$\x80-\xFF]+)\s*\.\s*)?`?[A-Za-z0-9_]+`?)/i',
            $statement,
            $match,
        ) !== 1) {
            return false;
        }
        $target = $match[1] ?? null;
        if (!is_string($target)) {
            return false;
        }

        return self::targetIsGuarded($target);
    }

    /**
     * The upgrade applicator may add a column to an audit table.
     * Application code still cannot.
     */
    public static function isUpgradeSchemaChange(string $sql): bool
    {
        if (!self::rejects($sql)) {
            return false;
        }

        return Preg::match('/^alter\s+table\b/i', self::trimMysqlSpace(self::withoutSqlComments($sql))) === 1;
    }

    /**
     * DROP TABLE IF EXISTS and a multi-table list both name the target after
     * the first keyword the simpler pattern looks for.
     */
    private static function dropTargetsGuardedTable(string $statement): bool
    {
        if (Preg::match('/^drop\s+(?:temporary\s+)?table\b/i', $statement) !== 1) {
            return false;
        }

        $rest = Preg::replace('/^drop\s+(?:temporary\s+)?table\s+(?:if\s+exists\s+)?/i', '', $statement);
        $rest = Preg::replace('/\s*;\s*$/', '', $rest);
        $rest = Preg::replace('/(?:\s+|(?<=`))(?:restrict|cascade)\s*;?\s*$/i', '', $rest);
        $targets = Preg::split('/\s*,\s*/', trim($rest));
        foreach ($targets as $target) {
            if (self::targetIsGuarded($target)) {
                return true;
            }
        }

        return false;
    }

    private static function renameTargetsGuardedTable(string $statement): bool
    {
        if (Preg::match('/^rename\s+table\b/i', $statement) !== 1) {
            return false;
        }

        $rest = Preg::replace('/^rename\s+table\s+/i', '', $statement);
        $rest = Preg::replace('/\s*;\s*$/', '', $rest);
        $parts = Preg::split('/\s*,\s*|\s+to\s+/i', $rest);
        foreach ($parts as $target) {
            if (self::targetIsGuarded($target)) {
                return true;
            }
        }

        return false;
    }

    private static function targetIsGuarded(string $target): bool
    {
        if (Preg::match('/`?([A-Za-z0-9_]+)`?\s*$/', trim($target), $match) !== 1) {
            return false;
        }
        $name = $match[1] ?? null;
        if (!is_string($name)) {
            return false;
        }

        return in_array(strtolower($name), self::TABLES, true);
    }


    /**
     * MariaDB CREATE OR REPLACE TABLE drops the existing table.
     * Replacing an audit table removes the rows the triggers protect.
     */
    private static function replacesAuditTable(string $statement): bool
    {
        if (Preg::match(
            '/^create\s+or\s+replace\s+table(?:\s+|(?=`))\s*(?:(?:`(?:[^`]|``)+`|[A-Za-z0-9_$\x80-\xFF]+)\s*\.\s*)?`?([A-Za-z0-9_]+)`?/i',
            $statement,
            $match,
        ) !== 1) {
            return false;
        }
        $name = $match[1] ?? null;
        if (!is_string($name)) {
            return false;
        }

        return in_array(strtolower($name), self::TABLES, true);
    }

    /**
     * MariaDB CREATE OR REPLACE TRIGGER replaces the installed trigger.
     * Replacing an audit trigger removes the guard on that table.
     */
    /**
     * Index of the TRIGGER keyword outside a quote or a backtick name.
     * A definer account may contain the letters of that word.
     */
    private static function triggerKeywordAt(string $statement): ?int
    {
        $length = strlen($statement);
        $i = 0;
        while ($i < $length) {
            $ch = $statement[$i];
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $i++;
                while ($i < $length) {
                    if ($statement[$i] === '\\' && ($i + 1) < $length) {
                        $i += 2;
                        continue;
                    }
                    $done = $statement[$i] === $quote;
                    $i++;
                    if ($done) {
                        break;
                    }
                }
                continue;
            }
            if ($ch === '`') {
                $end = strpos($statement, '`', $i + 1);
                $i = $end === false ? $length : $end + 1;
                continue;
            }
            $word = substr($statement, $i, 7);
            $before = $i === 0 ? ' ' : $statement[$i - 1];
            $after = ($i + 7) < $length ? $statement[$i + 7] : ' ';
            if (
                strcasecmp($word, 'trigger') === 0
                && !ctype_alnum($before)
                && $before !== '_'
                && $before !== '$'
                && !ctype_alnum($after)
                && $after !== '_'
                && $after !== '$'
            ) {
                return $i;
            }
            $i++;
        }

        return null;
    }

    private static function replacesAuditTrigger(string $statement): bool
    {
        if (Preg::match('/^create\s+or\s+replace\b/i', $statement) !== 1) {
            return false;
        }
        $at = self::triggerKeywordAt($statement);
        if ($at === null) {
            return false;
        }
        $after = substr($statement, $at + strlen('trigger'));
        if (Preg::match(
            '/^\s*(?:(?:`(?:[^`]|``)+`|[A-Za-z0-9_$\x80-\xFF]+)\s*\.\s*)?`?([A-Za-z0-9_]+)`?/i',
            $after,
            $match,
        ) !== 1) {
            return false;
        }
        $name = strtolower((string) ($match[1] ?? ''));
        foreach (AuditLogGrantPlan::triggerStatements() as $create) {
            if (Preg::match('/CREATE TRIGGER `([^`]+)`/', $create, $created) !== 1) {
                continue;
            }
            if (strtolower((string) ($created[1] ?? '')) === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * LOAD DATA and LOAD XML write rows. The audit tables have no insert trigger.
     */
    private static function loadsAuditTable(string $statement): bool
    {
        $visible = self::withoutStringLiterals($statement);
        if (Preg::match('/^load\s+(?:data|xml)\b/i', $visible) !== 1) {
            return false;
        }
        if (Preg::match(
            '/\binto\s+table(?:\s+|(?=`))\s*(?:(?:`(?:[^`]|``)+`|[A-Za-z0-9_$\x80-\xFF]+)\s*\.\s*)?`?([A-Za-z0-9_]+)`?/i',
            $visible,
            $match,
        ) !== 1) {
            return false;
        }
        $name = $match[1] ?? null;
        if (!is_string($name)) {
            return false;
        }

        return in_array(strtolower($name), self::TABLES, true);
    }

    /**
     * A statement that begins with a write keyword, after comments are gone.
     */
    private static function startsWithMutation(string $statement): bool
    {
        return Preg::match('/^(?:update|delete|replace|truncate|drop|alter|rename)\b/i', $statement) === 1;
    }

    /**
     * WITH ... UPDATE still writes. The table named inside the CTE does not.
     */
    private static function commonTableExpressionMutates(string $statement): bool
    {
        if (Preg::match('/^with\b/i', $statement) !== 1) {
            return false;
        }

        return Preg::match(
            '/\b(?:update|delete|replace|truncate)\b/i',
            self::withoutParentheses(self::withoutStringLiterals($statement)),
        ) === 1;
    }

    /**
     * UPDATE (log) names a table. A parenthesized SELECT stays a subquery.
     */
    private static function unwrapIdentifierParentheses(string $sql): string
    {
        $previous = null;
        $current = $sql;
        while ($current !== $previous) {
            $previous = $current;
            $current = self::unwrapOneNonSelectGroup($current);
        }

        return $current;
    }

    /**
     * A parenthesized join is still the statement's target. A SELECT
     * inside the parentheses is a subquery and stays wrapped.
     */
    private static function unwrapOneNonSelectGroup(string $sql): string
    {
        $length = strlen($sql);
        for ($start = 0; $start < $length; $start++) {
            $ch = $sql[$start];
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $start++;
                while ($start < $length) {
                    if ($sql[$start] === '\\' && ($start + 1) < $length) {
                        $start += 2;
                        continue;
                    }
                    if ($sql[$start] === $quote) {
                        break;
                    }
                    $start++;
                }
                continue;
            }
            if ($ch === '`') {
                $end = strpos($sql, '`', $start + 1);
                $start = $end === false ? $length - 1 : $end;
                continue;
            }
            if ($ch !== '(') {
                continue;
            }
            $end = self::matchingParenthesis($sql, $start);
            if ($end === null) {
                return $sql;
            }
            $inner = substr($sql, $start + 1, $end - $start - 1);
            $visible = Preg::replace('/`(?:[^`]|``)*`/', ' ', self::withoutStringLiterals($inner));
            $flat = $visible;
            while (str_contains($flat, '(')) {
                $open = strpos($flat, '(');
                $close = self::matchingParenthesis($flat, $open);
                if ($close === null) {
                    break;
                }
                $flat = substr($flat, 0, $open) . ' ' . substr($flat, $close + 1);
            }
            if (Preg::match('/\bselect\b/i', $flat) === 1) {
                continue;
            }

            return substr($sql, 0, $start) . ' ' . $inner . ' ' . substr($sql, $end + 1);
        }

        return $sql;
    }

    private static function matchingParenthesis(string $sql, int $start): ?int
    {
        $depth = 0;
        $length = strlen($sql);
        for ($i = $start; $i < $length; $i++) {
            $ch = $sql[$i];
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $i++;
                while ($i < $length) {
                    if ($sql[$i] === '\\' && ($i + 1) < $length) {
                        $i += 2;
                        continue;
                    }
                    if ($sql[$i] === $quote) {
                        break;
                    }
                    $i++;
                }
                continue;
            }
            if ($ch === '`') {
                $end = strpos($sql, '`', $i + 1);
                // The for-loop increments after continue, so stop on the closing quote.
                $i = $end === false ? $length : $end;
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * A subquery is not the statement's own target.
     */
    private static function withoutParentheses(string $sql): string
    {
        $length = strlen($sql);
        $out = '';
        $depth = 0;
        $i = 0;
        while ($i < $length) {
            $ch = $sql[$i];
            if ($ch === '`') {
                $end = strpos($sql, '`', $i + 1);
                $span = $end === false ? substr($sql, $i) : substr($sql, $i, $end - $i + 1);
                if ($depth === 0) {
                    $out .= $span;
                }
                $i = $end === false ? $length : $end + 1;
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                if ($depth === 0) {
                    $out .= $ch;
                }
                $i++;
                while ($i < $length) {
                    $inner = $sql[$i];
                    if ($depth === 0) {
                        $out .= $inner;
                    }
                    if ($inner === '\\' && ($i + 1) < $length) {
                        if ($depth === 0) {
                            $out .= $sql[$i + 1];
                        }
                        $i += 2;
                        continue;
                    }
                    $i++;
                    if ($inner === $quote) {
                        break;
                    }
                }
                continue;
            }
            if ($ch === '(') {
                $depth++;
                $i++;
                continue;
            }
            if ($ch === ')') {
                $depth = max(0, $depth - 1);
                $i++;
                continue;
            }
            if ($depth === 0) {
                $out .= $ch;
            }
            $i++;
        }

        return $out;
    }

    /**
     * Drop a comment that sits in front of the statement.
     */
    /**
     * Comments between tokens are whitespace. Text inside quotes stays.
     */

    /**
     * Index of the comment closer, ignoring a star-slash inside a string or a quoted name.
     */
    private static function commentEnd(string $sql, int $from): ?int
    {
        $length = strlen($sql);
        $i = $from;
        while ($i < $length) {
            $ch = $sql[$i];
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $i++;
                while ($i < $length) {
                    if ($sql[$i] === '\\' && ($i + 1) < $length) {
                        $i += 2;
                        continue;
                    }
                    if ($sql[$i] === $quote) {
                        $i++;
                        break;
                    }
                    $i++;
                }
                continue;
            }
            if ($ch === '`') {
                $end = strpos($sql, '`', $i + 1);
                $i = $end === false ? $length : $end + 1;
                continue;
            }
            $next = ($i + 1) < $length ? $sql[$i + 1] : '';
            $lineComment = $ch === '#'
                || ($ch === '-' && $next === '-' && self::startsMysqlDashComment(($i + 2) < $length ? $sql[$i + 2] : ''));
            if ($lineComment) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end + 1;
                continue;
            }
            if ($ch === '*' && ($i + 1) < $length && $sql[$i + 1] === '/') {
                return $i;
            }
            $i++;
        }

        return null;
    }

    private static function withoutSqlComments(string $sql): string
    {
        $length = strlen($sql);
        $out = '';
        $i = 0;
        while ($i < $length) {
            $ch = $sql[$i];
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $out .= $ch;
                $i++;
                while ($i < $length) {
                    $inner = $sql[$i];
                    $out .= $inner;
                    if ($inner === '\\' && ($i + 1) < $length) {
                        $out .= $sql[$i + 1];
                        $i += 2;
                        continue;
                    }
                    $i++;
                    if ($inner === $quote) {
                        break;
                    }
                }
                continue;
            }
            if ($ch === '`') {
                $end = strpos($sql, '`', $i + 1);
                if ($end === false) {
                    $out .= substr($sql, $i);
                    break;
                }
                $out .= substr($sql, $i, $end - $i + 1);
                $i = $end + 1;
                continue;
            }
            if ($ch === '/' && ($i + 1) < $length && $sql[$i + 1] === '*') {
                $third = $sql[$i + 2] ?? '';
                $fourth = $sql[$i + 3] ?? '';
                // /*M! and /*m! are executable. A comment that merely starts with M is not.
                $executableMark = $third === '!'
                    || (($third === 'M' || $third === 'm') && $fourth === '!');
                if ($executableMark) {
                    $found = self::commentEnd($sql, $i + 2);
                } else {
                    $pos = strpos($sql, '*/', $i + 2);
                    $found = $pos === false ? null : $pos;
                }
                $end = $found ?? false;
                $commentEnd = $found ?? $length;
                $innerStart = $i + 2;
                $executable = false;
                if ($innerStart < $commentEnd && $sql[$innerStart] === '!') {
                    $executable = true;
                    $innerStart++;
                } elseif (
                    ($innerStart + 1) < $commentEnd
                    && ($sql[$innerStart] === 'M' || $sql[$innerStart] === 'm')
                    && $sql[$innerStart + 1] === '!'
                ) {
                    $executable = true;
                    $innerStart += 2;
                }
                if ($executable) {
                    while ($innerStart < $commentEnd && ctype_digit($sql[$innerStart])) {
                        $innerStart++;
                    }
                    $inner = substr($sql, $innerStart, $commentEnd - $innerStart);
                    $out .= ' ' . self::withoutSqlComments($inner) . ' ';
                } else {
                    $out .= ' ';
                }
                $i = $end === false ? $length : $end + 2;
                continue;
            }
            $next = ($i + 2) < $length ? $sql[$i + 2] : '';
            $lineComment = ($ch === '#')
                || ($ch === '-' && ($i + 1) < $length && $sql[$i + 1] === '-'
                    && (($i + 2) >= $length || self::startsMysqlDashComment($next)));
            if ($lineComment) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end + 1;
                $out .= ' ';
                continue;
            }
            $out .= $ch;
            $i++;
        }

        return $out;
    }



    /**
     * MySQL treats a form feed as a space. PHP ltrim leaves it in place.
     */
    private static function trimMysqlSpace(string $sql): string
    {
        return ltrim($sql, " \t\n\r\v\f");
    }

    /**
     * MySQL starts a -- comment on a space or any control character.
     */
    private static function startsMysqlDashComment(string $byte): bool
    {
        if ($byte === '') {
            return true;
        }
        $ord = ord($byte);

        return $ord <= 32 || $ord === 127;
    }

    /**
     * Quoted text is not a table name. The quotes themselves become a space
     * so two tokens on either side do not join.
     */
    private static function withoutStringLiterals(string $sql): string
    {
        $length = strlen($sql);
        $out = '';
        $i = 0;
        while ($i < $length) {
            $ch = $sql[$i];
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $out .= ' ';
                $i++;
                while ($i < $length) {
                    $inner = $sql[$i];
                    if ($inner === '\\' && ($i + 1) < $length) {
                        $i += 2;
                        continue;
                    }
                    $i++;
                    if ($inner === $quote) {
                        break;
                    }
                }
                continue;
            }
            if ($ch === '`') {
                $end = strpos($sql, '`', $i + 1);
                if ($end === false) {
                    $out .= substr($sql, $i);
                    break;
                }
                $out .= substr($sql, $i, $end - $i + 1);
                $i = $end + 1;
                continue;
            }
            $out .= $ch;
            $i++;
        }

        return $out;
    }
}
