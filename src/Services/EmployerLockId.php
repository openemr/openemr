<?php

/**
 * The patient id a demographics save uses for the employer history lock.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

/**
 * The patient id a BIGINT column stores.
 *
 * An exponent is part of the value. A fraction rounds half up, which is
 * what the column keeps. A value the column rejects takes no lock.
 */
final class EmployerLockId
{
    public static function from(mixed $pid): int
    {
        if (is_int($pid)) {
            return $pid > 0 ? $pid : 0;
        }
        if (is_float($pid)) {
            if (!is_finite($pid) || $pid <= 0 || $pid >= (float) PHP_INT_MAX) {
                return 0;
            }
            $rounded = (int) round($pid, 0, PHP_ROUND_HALF_UP);

            return $rounded > 0 ? $rounded : 0;
        }
        if (!is_string($pid)) {
            return 0;
        }
        $pid = trim($pid);
        // MariaDB accepts one leading plus, then the same integer conversion.
        if (str_starts_with($pid, '+')) {
            $pid = substr($pid, 1);
        }
        if ($pid === '' || !ctype_digit($pid[0])) {
            return 0;
        }

        return self::storedInteger($pid);
    }

    /**
     * The integer a strict BIGINT column stores for this text, or 0 when
     * the column rejects it.
     */
    private static function storedInteger(string $pid): int
    {
        $index = 0;
        $length = strlen($pid);
        $digits = '';
        while ($index < $length && ctype_digit($pid[$index])) {
            $digits .= $pid[$index];
            $index++;
        }
        $fraction = '';
        if ($index < $length && $pid[$index] === '.') {
            $index++;
            while ($index < $length && ctype_digit($pid[$index])) {
                $fraction .= $pid[$index];
                $index++;
            }
        }
        $exponent = 0;
        if ($index < $length && ($pid[$index] === 'e' || $pid[$index] === 'E')) {
            $index++;
            $sign = 1;
            if ($index < $length && ($pid[$index] === '+' || $pid[$index] === '-')) {
                if ($pid[$index] === '-') {
                    $sign = -1;
                }
                $index++;
            }
            if ($index >= $length || !ctype_digit($pid[$index])) {
                return 0;
            }
            $exponentDigits = '';
            while ($index < $length && ctype_digit($pid[$index])) {
                $exponentDigits .= $pid[$index];
                $index++;
            }
            if (strlen($exponentDigits) > 6) {
                return 0;
            }
            $exponent = $sign * (int) $exponentDigits;
        }
        if ($index !== $length || ($digits === '' && $fraction === '')) {
            return 0;
        }

        return self::roundShift($digits, $fraction, $exponent);
    }

    private static function roundShift(string $digits, string $fraction, int $exponent): int
    {
        $all = $digits . $fraction;
        $scale = strlen($fraction) - $exponent;
        if ($scale <= 0) {
            return self::toInt($all . str_repeat('0', -$scale));
        }
        if ($scale >= strlen($all)) {
            $all = str_repeat('0', $scale - strlen($all)) . $all;
            $integer = '0';
            $marker = $all[0];
        } else {
            $cut = strlen($all) - $scale;
            $integer = substr($all, 0, $cut);
            $marker = $all[$cut];
        }
        if ($marker >= '5') {
            $integer = self::increment($integer);
        }

        return self::toInt($integer);
    }

    private static function increment(string $digits): string
    {
        $carry = 1;
        $out = '';
        for ($index = strlen($digits) - 1; $index >= 0; $index--) {
            $sum = (ord($digits[$index]) - 48) + $carry;
            $out = ($sum % 10) . $out;
            $carry = intdiv($sum, 10);
        }
        if ($carry === 1) {
            $out = '1' . $out;
        }

        return $out;
    }

    private static function toInt(string $digits): int
    {
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return 0;
        }
        if (strlen($digits) > strlen((string) PHP_INT_MAX)) {
            return 0;
        }
        if (strlen($digits) === strlen((string) PHP_INT_MAX) && strcmp($digits, (string) PHP_INT_MAX) > 0) {
            return 0;
        }
        $value = (int) $digits;

        return $value > 0 ? $value : 0;
    }
}
