<?php

/**
 * Copy diagnosis codes onto a fee line that was saved without one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use OpenEMR\BC\ServiceContainer;

final class FeeLineJustification
{
    /**
     * billing.justify is varchar(255). Save appends one colon, so the
     * comma-joined text has to stay within 254 characters. A code that
     * does not fit is left off whole. The count is only for the caller
     * that just ran apply().
     */
    private static int $omitted = 0;

    private static int $rejected = 0;

    public static function omittedCount(): int
    {
        return self::$omitted;
    }

    public static function rejectedCount(): int
    {
        return self::$rejected;
    }

    /**
     * A fee line with an empty justify value takes the diagnoses of the
     * type its code type names. A legacy flag with no type name still
     * takes every diagnosis on the same save. A line that already has
     * a justification is left as it was.
     * The text is the fee sheet's pre-save form: code type, a bar, the
     * code, and a comma between diagnoses. Save turns the commas into
     * colons and adds the trailing colon.
     *
     * @param array<int|string, mixed> $lines
     * @param array<string, array{diag: bool, just: string}> $codeTypes
     * @param list<array{code_type: string, code: string}> $extraDiagnoses
     * @return array<int|string, mixed>
     */
    public static function apply(array $lines, array $codeTypes, array $extraDiagnoses = []): array
    {
        self::$omitted = 0;
        self::$rejected = 0;
        if (!self::needsJustify($lines, $codeTypes)) {
            return $lines;
        }
        $wanted = self::wantedTokens($lines, $codeTypes);
        /** @var array<string, string> $all */
        $all = [];
        /** @var array<string, array<string, string>> $byType */
        $byType = [];
        $diagnosisSources = [...array_values($lines), ...$extraDiagnoses];
        foreach ($diagnosisSources as $line) {
            if (!is_array($line)) {
                continue;
            }
            $codeType = trim(self::text($line['code_type'] ?? null));
            $code = trim(self::text($line['code'] ?? null));
            if ($codeType === '' || $code === '' || self::marked($line['del'] ?? null)) {
                continue;
            }
            if (($codeTypes[$codeType]['diag'] ?? false) !== true) {
                continue;
            }
            if (!isset($wanted['*']) && !isset($wanted[$codeType])) {
                continue;
            }
            if (self::breaksJustify($codeType) || self::breaksJustify($code)) {
                self::$rejected++;
                continue;
            }
            $pair = $codeType . '|' . $code;
            $all[$pair] = $pair;
            $byType[$codeType][$pair] = $pair;
        }

        if ($all === []) {
            self::logRejected();
            return $lines;
        }

        /** @var array<string, string> $joinedFor */
        $joinedFor = [];
        /** @var array<string, true> $omittedPairs */
        $omittedPairs = [];
        $updated = [];
        foreach ($lines as $key => $line) {
            $token = self::eligibleToken($line, $codeTypes);
            if (is_array($line) && $token !== null) {
                if (!array_key_exists($token, $joinedFor)) {
                    $source = $token === '*' ? $all : ($byType[$token] ?? []);
                    $joinedFor[$token] = self::withinColumn($source, $omittedPairs);
                }
                if ($joinedFor[$token] !== '') {
                    $line['justify'] = $joinedFor[$token];
                    $line['justify_filled'] = true;
                }
            }
            $updated[$key] = $line;
        }

        self::$omitted = count($omittedPairs);
        self::logOmitted();
        self::logRejected();

        return $updated;
    }


    /**
     * @param array<int|string, mixed> $lines
     * @param array<string, array{diag: bool, just: string}> $codeTypes
     */
    private static function needsJustify(array $lines, array $codeTypes): bool
    {
        foreach ($lines as $line) {
            if (self::eligibleToken($line, $codeTypes) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Justification types named by a line that still needs a value.
     * A rejection or an omission counts only for one of these types.
     *
     * @param array<int|string, mixed> $lines
     * @param array<string, array{diag: bool, just: string}> $codeTypes
     * @return array<string, true>
     */
    private static function wantedTokens(array $lines, array $codeTypes): array
    {
        $wanted = [];
        foreach ($lines as $line) {
            $token = self::eligibleToken($line, $codeTypes);
            if ($token !== null) {
                $wanted[$token] = true;
            }
        }

        return $wanted;
    }

    /**
     * @param array<string, array{diag: bool, just: string}> $codeTypes
     */
    private static function eligibleToken(mixed $line, array $codeTypes): ?string
    {
        if (!is_array($line)) {
            return null;
        }
        $codeType = trim(self::text($line['code_type'] ?? null));
        $code = trim(self::text($line['code'] ?? null));
        $justify = trim(self::text($line['justify'] ?? null));
        $token = self::justifierToken($codeTypes[$codeType]['just'] ?? null);
        if (
            $codeType === ''
            || $code === ''
            || $token === ''
            || self::marked($line['del'] ?? null)
            || self::marked($line['billed'] ?? null)
            || ($line['justify_locked'] ?? false) === true
            || $justify !== ''
        ) {
            return null;
        }

        return $token;
    }

    /**
     * A comma, a colon, or a bar is the separator the fee sheet stores.
     * A code that already contains one would become another diagnosis.
     */
    private static function breaksJustify(string $value): bool
    {
        return str_contains($value, ',')
            || str_contains($value, ':')
            || str_contains($value, '|');
    }

    private static function logRejected(): void
    {
        if (self::$rejected === 0) {
            return;
        }
        ServiceContainer::getLogger()->warning(
            'Fee justification left off a diagnosis whose code contained a comma, colon, or bar',
            ['count' => self::$rejected],
        );
    }

    private static function logOmitted(): void
    {
        if (self::$omitted === 0) {
            return;
        }
        ServiceContainer::getLogger()->warning(
            'Fee justification stopped at the column limit',
            ['count' => self::$omitted],
        );
    }

    /**
     * @param array<mixed> $codeTypes
     * @return array<string, array{diag: bool, just: string}>
     */
    public static function flagsFrom(array $codeTypes): array
    {
        $flags = [];
        foreach ($codeTypes as $key => $info) {
            if (!is_array($info)) {
                continue;
            }
            $flags[(string) $key] = [
                'diag' => self::diagnosisType($info['diag'] ?? null),
                'just' => self::justifierToken($info['just'] ?? null),
            ];
        }

        return $flags;
    }

    /**
     * Filter posted LBF billing lines against editable stored rows, lock lines
     * that already have a stored justification, and apply auto-justification.
     *
     * @param array<mixed> $bill
     * @param callable(mixed): ?array<mixed> $editableLookup
     * @param array<string, array{diag: bool, just: string}> $codeTypeFlags
     * @param list<array{code_type: string, code: string}> $extraDiagnoses
     * @return array{lines: array<mixed>, omitted: int, rejected: int}
     */
    public static function prepareForSave(
        array $bill,
        callable $editableLookup,
        array $codeTypeFlags,
        array $extraDiagnoses = [],
    ): array {
        $activeLines = [];
        foreach ($bill as $lineKey => $line) {
            if (!is_array($line)) {
                $activeLines[$lineKey] = $line;
                continue;
            }
            if (($line['code_type'] ?? null) === 'COPAY') {
                $activeLines[$lineKey] = $line;
                continue;
            }
            $lineId = $line['id'] ?? null;
            if (in_array($lineId, [null, '', 0, '0'], true)) {
                $activeLines[$lineKey] = $line;
                continue;
            }
            $editable = $editableLookup($lineId);
            if ($editable === null) {
                continue;
            }
            $storedJustify = $editable['justify'] ?? null;
            if (is_string($storedJustify) && trim($storedJustify) !== '') {
                $line['justify_locked'] = true;
            }
            $activeLines[$lineKey] = $line;
        }

        $justified = self::apply($activeLines, $codeTypeFlags, $extraDiagnoses);

        return [
            'lines' => $justified,
            'omitted' => self::omittedCount(),
            'rejected' => self::rejectedCount(),
        ];
    }

    /**
     * Auto-filled justification may populate a blank stored value,
     * but never overwrites an existing stored justification.
     */
    public static function shouldWriteJustification(bool $autoFilled, string $storedJustify): bool
    {
        return !$autoFilled || $storedJustify === '';
    }

    /**
     * @param array<string, string> $diagnoses
     * @param array<string, true> $omittedPairs
     */
    private static function withinColumn(array $diagnoses, array &$omittedPairs): string
    {
        $kept = [];
        $length = 0;
        foreach ($diagnoses as $pair) {
            $add = ($kept === [] ? 0 : 1) + mb_strlen($pair, 'UTF-8');
            if ($length + $add + 1 > 255) {
                $omittedPairs[$pair] = true;
                continue;
            }
            $kept[] = $pair;
            $length += $add;
        }

        return implode(',', $kept);
    }

    private static function marked(mixed $value): bool
    {
        return in_array($value, [true, 1, '1'], true);
    }

    private static function diagnosisType(mixed $value): bool
    {
        return in_array($value, [true, 1, '1'], true);
    }

    /**
     * `code_types.ct_just` names the diagnosis type that may justify this
     * procedure. `*` is only the legacy "present" flag (`1` or `true`),
     * which has no type name and therefore still takes every diagnosis.
     */
    private static function justifierToken(mixed $value): string
    {
        if (is_string($value)) {
            $name = trim($value);
            if ($name === '' || $name === '0') {
                return '';
            }
            // ct_just is varchar, so the legacy "present" flag can arrive as the string '1'.
            if ($name === '1') {
                return '*';
            }

            return $name;
        }
        if ($value === true || $value === 1) {
            return '*';
        }

        return '';
    }

    private static function text(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }
}
