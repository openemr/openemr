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
     * A fee line with an empty justify value takes the diagnosis codes
     * on the same save. A line that already has one is left as it was.
     * The text is the fee sheet's pre-save form: code type, a bar, the
     * code, and a comma between diagnoses. Save turns the commas into
     * colons and adds the trailing colon.
     *
     * @param array<int|string, mixed> $lines
     * @param array<string, array{diag: bool, just: bool}> $codeTypes
     * @return array<int|string, mixed>
     */
    public static function apply(array $lines, array $codeTypes): array
    {
        self::$omitted = 0;
        self::$rejected = 0;
        if (!self::needsJustify($lines, $codeTypes)) {
            return $lines;
        }
        $diagnoses = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            $codeType = trim(self::text($line['code_type'] ?? null));
            $code = trim(self::text($line['code'] ?? null));
            if ($codeType === '' || $code === '' || !empty($line['del'])) {
                continue;
            }
            if (($codeTypes[$codeType]['diag'] ?? false) !== true) {
                continue;
            }
            if (self::breaksJustify($codeType) || self::breaksJustify($code)) {
                self::$rejected++;
                continue;
            }
            $diagnoses[$codeType . '|' . $code] = $codeType . '|' . $code;
        }

        if ($diagnoses === []) {
            self::logRejected();
            return $lines;
        }

        $joined = self::withinColumn($diagnoses);
        $updated = [];
        foreach ($lines as $key => $line) {
            if (!is_array($line)) {
                $updated[$key] = $line;
                continue;
            }
            $codeType = trim(self::text($line['code_type'] ?? null));
            $code = trim(self::text($line['code'] ?? null));
            $justify = trim(self::text($line['justify'] ?? null));
            if (
                $codeType !== ''
                && $code !== ''
                && ($codeTypes[$codeType]['just'] ?? false) === true
                && empty($line['del'])
                && empty($line['billed'])
                && $justify === ''
            ) {
                $line['justify'] = $joined;
            }
            $updated[$key] = $line;
        }

        self::logRejected();

        return $updated;
    }


    /**
     * @param array<int|string, mixed> $lines
     * @param array<string, array{diag: bool, just: bool}> $codeTypes
     */
    private static function needsJustify(array $lines, array $codeTypes): bool
    {
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            $codeType = trim(self::text($line['code_type'] ?? null));
            $code = trim(self::text($line['code'] ?? null));
            $justify = trim(self::text($line['justify'] ?? null));
            if (
                $codeType !== ''
                && $code !== ''
                && ($codeTypes[$codeType]['just'] ?? false) === true
                && empty($line['del'])
                && empty($line['billed'])
                && $justify === ''
            ) {
                return true;
            }
        }

        return false;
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
        error_log(
            'Fee justification left off a diagnosis whose code contained a comma, colon, or bar. Count: '
            . self::$rejected
        );
    }

    /**
     * @param array<mixed> $codeTypes
     * @return array<string, array{diag: bool, just: bool}>
     */
    public static function flagsFrom(array $codeTypes): array
    {
        $flags = [];
        foreach ($codeTypes as $key => $info) {
            if (!is_array($info)) {
                continue;
            }
            $flags[(string) $key] = [
                'diag' => !empty($info['diag']),
                'just' => !empty($info['just']),
            ];
        }

        return $flags;
    }

    /**
     * @param array<string, string> $diagnoses
     */
    private static function withinColumn(array $diagnoses): string
    {
        $kept = [];
        $length = 0;
        foreach ($diagnoses as $pair) {
            $add = ($kept === [] ? 0 : 1) + strlen($pair);
            if ($length + $add + 1 > 255) {
                self::$omitted++;
                continue;
            }
            $kept[] = $pair;
            $length += $add;
        }
        if (self::$omitted > 0) {
            error_log('Fee justification stopped at the column limit. Omitted diagnosis count: ' . self::$omitted);
        }

        return implode(',', $kept);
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
