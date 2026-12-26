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
 * An exponent is part of the value. A fraction rounds half up.
 * Trailing junk is cut off, and a value past the column maximum
 * is clamped, which is what an empty SQL mode stores.
 */
final class EmployerLockId
{
    public static function from(mixed $pid): int
    {
        if (is_int($pid)) {
            return $pid > 0 ? $pid : 0;
        }
        if (is_float($pid)) {
            if (!is_finite($pid) || $pid <= 0) {
                return 0;
            }
            if ($pid >= (float) PHP_INT_MAX) {
                return PHP_INT_MAX;
            }
            $rounded = (int) round($pid, 0, PHP_ROUND_HALF_UP);

            return $rounded > 0 ? $rounded : 0;
        }
        if (!is_string($pid)) {
            return 0;
        }
        // Space and form feed are ignored. A NUL is not whitespace.
        $pid = trim($pid, " \t\n\r\v\f");
        // MariaDB accepts one leading plus, then the same integer conversion.
        if (str_starts_with($pid, '+')) {
            $pid = substr($pid, 1);
        }
        if ($pid === '' || ($pid[0] !== '.' && !ctype_digit($pid[0]))) {
            return 0;
        }

        return self::storedInteger($pid);
    }

    /**
     * The integer a BIGINT column stores for this text under an empty SQL mode.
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
            $exponentDigits = '';
            while ($index < $length && ctype_digit($pid[$index])) {
                $exponentDigits .= $pid[$index];
                $index++;
            }
            $exponentDigits = ltrim($exponentDigits, '0');
            if ($exponentDigits === '') {
                $exponent = 0;
            } elseif (strlen($exponentDigits) > 9) {
                if (ltrim($digits . $fraction, '0') === '') {
                    return 0;
                }

                return $sign < 0 ? 0 : PHP_INT_MAX;
            } else {
                $exponent = $sign * (int) $exponentDigits;
            }
        }
        if ($digits === '' && $fraction === '') {
            return 0;
        }

        return self::roundShift($digits, $fraction, $exponent);
    }

    private static function roundShift(string $digits, string $fraction, int $exponent): int
    {
        $significand = ltrim($digits . $fraction, '0');
        if ($significand === '') {
            return 0;
        }
        // Leading zeros are not magnitude. 0.5e19 is 5e18, not an overflow.
        $power = $exponent - strlen($fraction);
        if ($power >= 0) {
            if (strlen($significand) + $power > strlen((string) PHP_INT_MAX)) {
                return PHP_INT_MAX;
            }

            return self::toInt($significand . str_repeat('0', $power));
        }
        $shift = -$power;
        if ($shift > strlen($significand)) {
            return 0;
        }
        if ($shift === strlen($significand)) {
            return $significand[0] >= '5' ? 1 : 0;
        }
        $cut = strlen($significand) - $shift;
        $integer = substr($significand, 0, $cut);
        if ($significand[$cut] >= '5') {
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
            return PHP_INT_MAX;
        }
        if (strlen($digits) === strlen((string) PHP_INT_MAX) && strcmp($digits, (string) PHP_INT_MAX) > 0) {
            return PHP_INT_MAX;
        }
        $value = (int) $digits;

        return $value > 0 ? $value : 0;
    }
}
