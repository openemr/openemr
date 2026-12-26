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
            if ($codeType === '' || $code === '' || self::marked($line['del'] ?? null)) {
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
                && !self::marked($line['del'] ?? null)
                && !self::marked($line['billed'] ?? null)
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
                && !self::marked($line['del'] ?? null)
                && !self::marked($line['billed'] ?? null)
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
        ServiceContainer::getLogger()->warning(
            'Fee justification left off a diagnosis whose code contained a comma, colon, or bar',
            ['count' => self::$rejected],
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
                'diag' => self::diagnosisType($info['diag'] ?? null),
                'just' => self::acceptsJustify($info['just'] ?? null),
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
            $add = ($kept === [] ? 0 : 1) + mb_strlen($pair, 'UTF-8');
            if ($length + $add + 1 > 255) {
                self::$omitted++;
                continue;
            }
            $kept[] = $pair;
            $length += $add;
        }
        if (self::$omitted > 0) {
            ServiceContainer::getLogger()->warning(
                'Fee justification stopped at the column limit',
                ['count' => self::$omitted],
            );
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
     * `code_types.just` is the justifier's code-type name, or empty.
     * A test may pass `1` or `true` for the same "present" case.
     */
    private static function acceptsJustify(mixed $value): bool
    {
        if (is_string($value)) {
            return $value !== '' && $value !== '0';
        }

        return $value === true || $value === 1;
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
