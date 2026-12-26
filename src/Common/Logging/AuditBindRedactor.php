<?php

/**
 * Drop a social security number out of an audit comment.
 *
 * The comment keeps the statement and the other bound values. A bind
 * that belongs to the ss or ssn column is replaced. Placeholders inside
 * quotes or comments are not binds.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging;

final class AuditBindRedactor
{
    /**
     * @param array<int|string, mixed> $binds
     */
    public static function comment(string $statement, array $binds): string
    {
        $columns = self::columns($statement);
        $parts = [];
        foreach ($binds as $index => $value) {
            $column = is_int($index) ? ($columns[$index] ?? '') : '';
            $parts[] = self::isSensitive($column) ? "'[redacted]'" : self::quote($value);
        }

        if ($parts === []) {
            return $statement;
        }

        return $statement . ' (' . implode(',', $parts) . ')';
    }

    /**
     * Column name for each bind, in order. An unknown placeholder is an
     * empty string so a later social-security bind stays aligned.
     *
     * @return list<string>
     */
    public static function columns(string $statement): array
    {
        $tokens = self::tokens($statement);
        $verb = self::statementVerb($tokens);
        if ($verb === 'update') {
            return self::assignmentColumns($tokens);
        }
        if ($verb !== 'insert' && $verb !== 'replace') {
            return [];
        }
        if (self::wordBefore($tokens, 'select', ['values', 'value', 'set'])) {
            return self::selectInsertColumns($tokens);
        }
        if (self::wordBefore($tokens, 'set', ['values', 'value'])) {
            return self::assignmentColumns($tokens);
        }

        return self::insertValueColumns($tokens);
    }


    /**
     * Placeholders in the SELECT list follow the INSERT column list.
     * A placeholder after FROM or WHERE is not one of those columns.
     *
     * @param list<array{k: string, t: string}> $tokens
     * @return list<string>
     */
    private static function selectInsertColumns(array $tokens): array
    {
        $columns = self::columnList($tokens);
        $names = [];
        $count = count($tokens);
        $depth = 0;
        $index = 0;
        $inSelect = false;
        $base = 0;
        $position = 0;
        $acceptWrappedSelect = false;
        $previousWord = '';
        $placeholders = 0;
        $starWidth = 0;
        $unknownStar = false;
        $afterList = false;
        $selectFinished = false;
        $skipCte = false;
        $cteDepth = 0;
        $stops = ['from', 'where', 'group', 'having', 'order', 'limit', 'union', 'intersect', 'except', 'on'];
        while ($index < $count) {
            $token = $tokens[$index];
            if ($afterList) {
                if ($token['k'] === 'punct' && $token['t'] === ')') {
                    $closed = self::depth($token, $depth);
                    if ($closed < $base && $closed > 0) {
                        $base = $closed;
                    }
                }
                $listed = $token['k'] === 'word' ? strtolower($token['t']) : '';
                if (($listed === 'order' || $listed === 'limit') && $depth === 0) {
                    $selectFinished = true;
                }
                if (
                    !$selectFinished
                    && in_array($listed, ['union', 'intersect', 'except'], true)
                    && ($depth === 0 || $depth === $base)
                ) {
                    $afterList = false;
                    $inSelect = false;
                    $position = 0;
                    $starWidth = 0;
                    $unknownStar = false;
                    if ($depth === 0) {
                        $base = 0;
                        $acceptWrappedSelect = false;
                    }
                } elseif (
                    $token['k'] === 'word'
                    && strcasecmp($token['t'], 'on') === 0
                    && self::duplicateUpdateAt($tokens, $index)
                ) {
                    return array_merge($names, self::duplicateAssignments($tokens, $index));
                } elseif ($token['k'] === 'ph') {
                    $names[] = '';
                }
                $depth = self::depth($token, $depth);
                $index++;
                continue;
            }
            if (!$inSelect) {
                if ($skipCte && $depth <= $cteDepth) {
                    $skipCte = false;
                }
                $wrapped = $depth >= 1 && $acceptWrappedSelect;
                if (
                    $token['k'] === 'word'
                    && strcasecmp($token['t'], 'select') === 0
                    && !$skipCte
                    && ($depth === 0 || $wrapped)
                ) {
                    $inSelect = true;
                    $base = $depth;
                } elseif ($token['k'] === 'ph') {
                    $names[] = '';
                }
                if ($token['k'] === 'punct' && $token['t'] === '(' && strcasecmp($previousWord, 'as') === 0) {
                    $skipCte = true;
                    $cteDepth = $depth;
                }
                if ($depth === 0 && $token['k'] === 'punct' && $token['t'] === '(') {
                    $acceptWrappedSelect = strcasecmp($previousWord, 'as') !== 0;
                }
                if ($token['k'] === 'word') {
                    $previousWord = $token['t'];
                } else {
                    $previousWord = '';
                }
                $depth = self::depth($token, $depth);
                $index++;
                continue;
            }
            if (
                $depth === $base
                && $token['k'] === 'word'
                && in_array(strtolower($token['t']), $stops, true)
            ) {
                self::advanceItem($names, $columns, $position, $placeholders, $starWidth, $unknownStar);
                if (in_array(strtolower($token['t']), ['union', 'intersect', 'except'], true)) {
                    $inSelect = false;
                    $position = 0;
                    $starWidth = 0;
                    $unknownStar = false;
                    if ($base === 0) {
                        $acceptWrappedSelect = false;
                    }
                    $depth = self::depth($token, $depth);
                    $index++;
                    continue;
                }
                if (strcasecmp($token['t'], 'on') === 0 && self::duplicateUpdateAt($tokens, $index)) {
                    return array_merge($names, self::duplicateAssignments($tokens, $index));
                }
                $afterList = true;
                $inSelect = false;
                $depth = self::depth($token, $depth);
                $index++;
                continue;
            }
            $nextDepth = self::depth($token, $depth);
            if ($depth === $base && $token['k'] === 'punct' && $token['t'] === '*' && self::isSelectStar($tokens, $index)) {
                $alias = '';
                if (
                    $index >= 2
                    && $tokens[$index - 1]['t'] === '.'
                    && ($tokens[$index - 2]['k'] === 'word' || $tokens[$index - 2]['k'] === 'ident')
                ) {
                    $alias = $tokens[$index - 2]['t'];
                }
                $width = $alias !== '' ? self::derivedWidth($tokens, $alias) : 0;
                if ($width > 0) {
                    $starWidth += $width;
                } else {
                    $starWidth += 1;
                    $unknownStar = true;
                }
                $depth = $nextDepth;
                $index++;
                continue;
            }
            if ($nextDepth < $base) {
                self::advanceItem($names, $columns, $position, $placeholders, $starWidth, $unknownStar);
                $afterList = true;
                $inSelect = false;
                $depth = $nextDepth;
                if ($nextDepth > 0) {
                    $base = $nextDepth;
                }
                $index++;
                continue;
            }
            if ($depth === $base && $token['k'] === 'punct' && $token['t'] === ',') {
                self::advanceItem($names, $columns, $position, $placeholders, $starWidth, $unknownStar);
                $depth = $nextDepth;
                $index++;
                continue;
            }
            if ($token['k'] === 'ph') {
                $placeholders++;
            }
            $depth = $nextDepth;
            $index++;
        }
        if ($placeholders > 0 || $starWidth > 0) {
            self::advanceItem($names, $columns, $position, $placeholders, $starWidth, $unknownStar);
        }
        while ($index < $count) {
            $token = $tokens[$index];
            if (
                $token['k'] === 'word'
                && strcasecmp($token['t'], 'on') === 0
                && self::duplicateUpdateAt($tokens, $index)
            ) {
                return array_merge($names, self::duplicateAssignments($tokens, $index));
            }
            if ($token['k'] === 'ph') {
                $names[] = '';
            }
            $index++;
        }

        return $names;
    }

    /**
     * @param list<array{k: string, t: string}> $tokens
     * @return list<string>
     */
    private static function assignmentColumns(array $tokens): array
    {
        $names = [];
        $count = count($tokens);
        $depth = 0;
        $index = 0;
        $sawSet = false;
        while ($index < $count) {
            $token = $tokens[$index];
            $depth = self::depth($token, $depth);
            if ($depth === 0 && $token['k'] === 'word' && strcasecmp($token['t'], 'set') === 0) {
                $sawSet = true;
                $index++;
                break;
            }
            // A placeholder inside a join condition is still a bind.
            if ($token['k'] === 'ph') {
                $names[] = '';
            }
            $index++;
        }
        if (!$sawSet) {
            return $names;
        }

        while ($index < $count) {
            $column = '';
            while ($index < $count) {
                $token = $tokens[$index];
                $depth = self::depth($token, $depth);
                if ($depth === 0 && $token['k'] === 'punct' && $token['t'] === '=') {
                    $index++;
                    break;
                }
                if ($token['k'] === 'word' || $token['k'] === 'ident') {
                    $column = $token['t'];
                }
                $index++;
            }
            $placeholders = 0;
            $stop = false;
            while ($index < $count) {
                $token = $tokens[$index];
                if (
                    $depth === 0
                    && $token['k'] === 'word'
                    && self::isStop($token['t'])
                ) {
                    $stop = true;
                    break;
                }
                $nextDepth = self::depth($token, $depth);
                if ($depth === 0 && $token['k'] === 'punct' && $token['t'] === ',') {
                    $index++;
                    $depth = $nextDepth;
                    break;
                }
                if ($token['k'] === 'ph') {
                    $placeholders++;
                }
                $depth = $nextDepth;
                $index++;
            }
            for ($copy = 0; $copy < $placeholders; $copy++) {
                $names[] = $column;
            }
            if ($stop) {
                break;
            }
        }

        return array_merge($names, self::duplicateAssignments($tokens, $index));
    }

    /**
     * @param list<array{k: string, t: string}> $tokens
     * @return list<string>
     */
    private static function insertValueColumns(array $tokens): array
    {
        $columns = self::columnList($tokens);
        $names = [];
        $count = count($tokens);
        $depth = 0;
        $index = 0;
        $inValues = false;
        $previousWord = '';
        while ($index < $count) {
            $token = $tokens[$index];
            if (!$inValues) {
                $depth = self::depth($token, $depth);
                if (
                    $depth === 0
                    && $token['k'] === 'word'
                    && (strcasecmp($token['t'], 'values') === 0 || strcasecmp($token['t'], 'value') === 0)
                    && !self::namesATable($previousWord)
                ) {
                    $inValues = true;
                }
                if ($token['k'] === 'word') {
                    $previousWord = $token['t'];
                } elseif ($token['k'] === 'punct' && $token['t'] === '.') {
                    $previousWord = '.';
                } else {
                    $previousWord = '';
                }
                $index++;
                continue;
            }
            if ($depth === 0 && $token['k'] === 'word' && self::isStop($token['t'])) {
                break;
            }
            if ($token['k'] === 'punct' && $token['t'] === '(' && $depth === 0) {
                $index++;
                $depth = 1;
                $position = 0;
                $placeholders = 0;
                while ($index < $count && $depth > 0) {
                    $token = $tokens[$index];
                    $nextDepth = self::depth($token, $depth);
                    if ($depth === 1 && $token['k'] === 'punct' && $token['t'] === ',') {
                        self::emitColumn($names, $columns, $position, $placeholders);
                        $position++;
                        $placeholders = 0;
                    } elseif ($token['k'] === 'ph') {
                        $placeholders++;
                    }
                    $depth = $nextDepth;
                    $index++;
                }
                self::emitColumn($names, $columns, $position, $placeholders);
                continue;
            }
            $depth = self::depth($token, $depth);
            $index++;
        }

        return array_merge($names, self::duplicateAssignments($tokens, $index));
    }

    /**
     * @param list<array{k: string, t: string}> $tokens
     * @return list<string>
     */
    private static function duplicateAssignments(array $tokens, int $index): array
    {
        if (!self::duplicateUpdateAt($tokens, $index)) {
            return [];
        }
        $skipped = 0;
        $count = count($tokens);
        while ($index < $count && $skipped < 4) {
            if ($tokens[$index]['k'] === 'word') {
                $skipped++;
            }
            $index++;
        }

        return self::assignmentColumns(array_merge(
            [['k' => 'word', 't' => 'SET']],
            array_slice($tokens, $index)
        ));
    }

    /**
     * @param list<string> $names
     * @param list<string> $columns
     */
    private static function emitColumn(array &$names, array $columns, int $position, int $placeholders): void
    {
        $column = $columns[$position] ?? '';
        for ($copy = 0; $copy < $placeholders; $copy++) {
            $names[] = $column;
        }
    }

    /**
     * @param list<string> $names
     * @param list<string> $columns
     */
    private static function advanceItem(
        array &$names,
        array $columns,
        int &$position,
        int &$placeholders,
        int &$starWidth,
        bool $unknownStar,
    ): void {
        if ($starWidth > 0) {
            $position += $starWidth;
            $starWidth = 0;
            $placeholders = 0;

            return;
        }
        if ($unknownStar && $placeholders > 0) {
            $column = '';
            $remaining = count($columns);
            for ($index = $position; $index < $remaining; $index++) {
                if (self::isSensitive($columns[$index])) {
                    $column = $columns[$index];
                    break;
                }
            }
            for ($copy = 0; $copy < $placeholders; $copy++) {
                $names[] = $column;
            }
            $position++;
            $placeholders = 0;

            return;
        }
        self::emitColumn($names, $columns, $position, $placeholders);
        $position++;
        $placeholders = 0;
    }

    /**
     * How many columns alias.* projects, from the subquery that defines the alias.
     *
     * @param list<array{k: string, t: string}> $tokens
     */
    private static function derivedWidth(array $tokens, string $alias): int
    {
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            if ($token['k'] !== 'word' && $token['k'] !== 'ident') {
                continue;
            }
            if (strcasecmp($token['t'], $alias) !== 0) {
                continue;
            }
            $as = $index >= 1
                && $tokens[$index - 1]['k'] === 'word'
                && strcasecmp($tokens[$index - 1]['t'], 'as') === 0;
            $close = $as ? $index - 2 : $index - 1;
            if ($close < 0 || $tokens[$close]['t'] !== ')') {
                continue;
            }
            $depth = 0;
            for ($cursor = $close; $cursor >= 0; $cursor--) {
                if ($tokens[$cursor]['t'] === ')') {
                    $depth++;
                } elseif ($tokens[$cursor]['t'] === '(') {
                    $depth--;
                    if ($depth === 0) {
                        return self::selectItemCount(array_slice($tokens, $cursor + 1, $close - $cursor - 1));
                    }
                }
            }
        }

        return 0;
    }

    /**
     * A star that projects columns. A times sign between two values is not one.
     *
     * @param list<array{k: string, t: string}> $tokens
     */
    private static function isSelectStar(array $tokens, int $index): bool
    {
        if ($index < 1) {
            return true;
        }
        $previous = $tokens[$index - 1];
        if ($previous['t'] === '.' || $previous['t'] === ',') {
            return true;
        }

        return $previous['k'] === 'word' && strcasecmp($previous['t'], 'select') === 0;
    }

    /**
     * @param list<array{k: string, t: string}> $tokens
     */
    private static function selectItemCount(array $tokens): int
    {
        $depth = 0;
        $inSelect = false;
        $items = 0;
        $sawItem = false;
        foreach ($tokens as $token) {
            $word = $token['k'] === 'word' ? strtolower($token['t']) : '';
            if (!$inSelect) {
                if ($word === 'select' && $depth === 0) {
                    $inSelect = true;
                }
                $depth = self::depth($token, $depth);
                continue;
            }
            if (
                $depth === 0
                && in_array($word, ['from', 'where', 'group', 'having', 'order', 'limit', 'union', 'intersect', 'except'], true)
            ) {
                break;
            }
            if ($depth === 0 && $token['k'] === 'punct' && $token['t'] === '*') {
                return 0;
            }
            if ($depth === 0 && $token['t'] === ',') {
                $items++;
                $sawItem = false;
                $depth = self::depth($token, $depth);
                continue;
            }
            $sawItem = true;
            $depth = self::depth($token, $depth);
        }
        if ($sawItem) {
            $items++;
        }

        return $items;
    }

    /**
     * @param list<array{k: string, t: string}> $tokens
     * @return list<string>
     */
    private static function columnList(array $tokens): array
    {
        $columns = [];
        $depth = 0;
        $collecting = false;
        $previous = '';
        $sawVerb = false;
        foreach ($tokens as $token) {
            $word = $token['k'] === 'word' ? strtolower($token['t']) : '';
            $isValuesWord = $word === 'values' || $word === 'value';
            if (!$collecting && $depth === 0 && $word !== '') {
                if ($word === 'insert' || $word === 'replace') {
                    $sawVerb = true;
                } elseif ($sawVerb && $word === 'with') {
                    // The column list comes before WITH.
                    // A list after WITH belongs to the common table.
                    break;
                } elseif (
                    $word === 'select'
                    || ($isValuesWord && !self::namesATable($previous))
                ) {
                    break;
                }
            }
            if ($token['k'] === 'punct' && $token['t'] === '(') {
                $depth++;
                if ($depth === 1 && $sawVerb && strcasecmp($previous, 'partition') !== 0) {
                    $collecting = true;
                }
                $previous = '';
                continue;
            }
            if ($token['k'] === 'punct' && $token['t'] === ')') {
                if ($depth === 1 && $collecting) {
                    break;
                }
                $depth = max(0, $depth - 1);
                continue;
            }
            if ($token['k'] === 'word') {
                $previous = $token['t'];
            } elseif ($token['k'] === 'punct' && $token['t'] === '.') {
                $previous = '.';
            } else {
                $previous = '';
            }
            if ($collecting && $depth === 1 && ($token['k'] === 'word' || $token['k'] === 'ident')) {
                if (
                    $columns === []
                    && $token['k'] === 'word'
                    && in_array(strtolower($token['t']), ['select', 'with'], true)
                ) {
                    $collecting = false;
                    break;
                }
                $columns[] = $token['t'];
            }
        }

        return $columns;
    }

    /**
     * INSERT IGNORE and REPLACE LOW_PRIORITY can omit INTO. The next word is still the table.
     */
    private static function namesATable(string $previous): bool
    {
        return in_array(strtolower($previous), [
            'into',
            'insert',
            'replace',
            'with',
            'recursive',
            'as',
            'ignore',
            'low_priority',
            'delayed',
            'high_priority',
            '.',
        ], true);
    }

    /**
     * @param list<array{k: string, t: string}> $tokens
     */
    private static function duplicateUpdateAt(array $tokens, int $index): bool
    {
        $words = [];
        $count = count($tokens);
        for ($cursor = $index; $cursor < $count && count($words) < 4; $cursor++) {
            if ($tokens[$cursor]['k'] === 'word') {
                $words[] = strtolower($tokens[$cursor]['t']);
            }
        }

        return $words === ['on', 'duplicate', 'key', 'update'];
    }

    /**
     * @param list<array{k: string, t: string}> $tokens
     * @param list<string> $earlier
     */
    private static function wordBefore(array $tokens, string $want, array $earlier): bool
    {
        $depth = 0;
        $previous = '';
        foreach ($tokens as $token) {
            $word = $token['k'] === 'word' ? strtolower($token['t']) : '';
            $seesSelect = $want === 'select' && $word === 'select' && $depth >= 1;
            if (($depth === 0 || $seesSelect) && $word !== '') {
                $tableName = self::namesATable($previous);
                if (in_array($word, $earlier, true) && !$tableName) {
                    return false;
                }
                if ($word === $want) {
                    return true;
                }
            }
            if ($token['k'] === 'word' || ($token['k'] === 'punct' && $token['t'] === '.')) {
                $previous = $token['k'] === 'word' ? $word : '.';
            } elseif ($token['k'] !== 'punct' || $token['t'] !== '(') {
                $previous = '';
            }
            $depth = self::depth($token, $depth);
        }

        return false;
    }

    /**
     * The statement verb after a leading WITH clause.
     *
     * @param list<array{k: string, t: string}> $tokens
     */
    private static function statementVerb(array $tokens): string
    {
        $depth = 0;
        $afterWith = false;
        foreach ($tokens as $token) {
            $nextDepth = self::depth($token, $depth);
            if ($depth === 0 && $token['k'] === 'word') {
                $word = strtolower($token['t']);
                if ($word === 'with') {
                    $afterWith = true;
                    $depth = $nextDepth;
                    continue;
                }
                if ($afterWith && !in_array($word, ['select', 'update', 'insert', 'replace', 'delete'], true)) {
                    $depth = $nextDepth;
                    continue;
                }

                return $word;
            }
            $depth = $nextDepth;
        }

        return '';
    }

    /**
     * @param array{k: string, t: string} $token
     */
    private static function depth(array $token, int $depth): int
    {
        if ($token['k'] === 'punct' && $token['t'] === '(') {
            return $depth + 1;
        }
        if ($token['k'] === 'punct' && $token['t'] === ')') {
            return max(0, $depth - 1);
        }

        return $depth;
    }

    private static function isStop(string $word): bool
    {
        return in_array(strtolower($word), ['where', 'order', 'limit', 'on'], true);
    }

    /**
     * @return list<array{k: string, t: string}>
     */
    private static function tokens(string $sql): array
    {
        $tokens = [];
        $length = strlen($sql);
        $index = 0;
        while ($index < $length) {
            $character = $sql[$index];
            if (in_array($character, [' ', "\n", "\r", "\t"], true)) {
                $index++;
                continue;
            }
            $next = $sql[$index + 1] ?? '';
            if ($character === '-' && $next === '-') {
                $after = $sql[$index + 2] ?? '';
                if ($after === '' || ctype_space($after) || ord($after) < 32) {
                    $end = strpos($sql, "\n", $index);
                    $index = $end === false ? $length : $end + 1;
                    continue;
                }
            }
            if ($character === '#') {
                $end = strpos($sql, "\n", $index);
                $index = $end === false ? $length : $end + 1;
                continue;
            }
            if ($character === '/' && $next === '*') {
                $cursor = $index + 2;
                $executable = ($sql[$cursor] ?? '') === '!';
                if (!$executable && ($sql[$cursor] ?? '') === 'M' && ($sql[$cursor + 1] ?? '') === '!') {
                    $executable = true;
                    $cursor++;
                }
                if ($executable) {
                    $cursor++;
                    while ($cursor < $length && ctype_digit($sql[$cursor])) {
                        $cursor++;
                    }
                    $index = $cursor;
                    continue;
                }
                $end = strpos($sql, '*/', $index + 2);
                $index = $end === false ? $length : $end + 2;
                continue;
            }
            if ($character === '*' && $next === '/') {
                $index += 2;
                continue;
            }
            if (in_array($character, ["'", '"', '`'], true)) {
                $quote = $character;
                $index++;
                $body = '';
                while ($index < $length) {
                    if ($sql[$index] === '\\' && $quote !== '`') {
                        $body .= $sql[$index + 1] ?? '';
                        $index += 2;
                        continue;
                    }
                    if ($sql[$index] === $quote) {
                        if (($sql[$index + 1] ?? '') === $quote) {
                            $body .= $quote;
                            $index += 2;
                            continue;
                        }
                        $index++;
                        break;
                    }
                    $body .= $sql[$index];
                    $index++;
                }
                $tokens[] = ['k' => $quote === '`' ? 'ident' : 'lit', 't' => $body];
                continue;
            }
            if ($character === '?') {
                $tokens[] = ['k' => 'ph', 't' => '?'];
                $index++;
                continue;
            }
            $ident = ctype_alpha($character) || in_array($character, ['_', '$'], true) || ord($character) >= 0x80;
            if ($ident) {
                $end = $index + 1;
                while ($end < $length) {
                    $ahead = $sql[$end];
                    if (ctype_alnum($ahead) || in_array($ahead, ['_', '$'], true) || ord($ahead) >= 0x80) {
                        $end++;
                        continue;
                    }
                    break;
                }
                $tokens[] = ['k' => 'word', 't' => substr($sql, $index, $end - $index)];
                $index = $end;
                continue;
            }
            $tokens[] = ['k' => 'punct', 't' => $character];
            $index++;
        }

        return $tokens;
    }

    private static function isSensitive(string $column): bool
    {
        $name = strtolower($column);

        return $name === 'ss' || $name === 'ssn';
    }

    private static function quote(mixed $value): string
    {
        if (is_scalar($value) || $value === null || $value instanceof \Stringable) {
            $text = (string) $value;
        } else {
            $text = get_debug_type($value);
        }

        return "'" . $text . "'";
    }
}
