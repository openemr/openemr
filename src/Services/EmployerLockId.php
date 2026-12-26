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
 * The patient id MariaDB stores in an integer column.
 *
 * A trailing dot, a fraction, or an exponent still stores the leading integer.
 * The lock uses that same integer so the write cannot skip it.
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

            return (int) $pid;
        }
        if (!is_string($pid)) {
            return 0;
        }
        $pid = trim($pid);
        // MariaDB accepts one leading plus, then the same integer cast.
        if (str_starts_with($pid, '+')) {
            $pid = substr($pid, 1);
        }
        if ($pid === '' || !ctype_digit($pid[0])) {
            return 0;
        }
        $value = 0;
        $index = 0;
        $length = strlen($pid);
        while ($index < $length && ctype_digit($pid[$index])) {
            $digit = ord($pid[$index]) - 48;
            if ($value > intdiv(PHP_INT_MAX - $digit, 10)) {
                return 0;
            }
            $value = ($value * 10) + $digit;
            $index++;
        }

        return $value > 0 ? $value : 0;
    }
}
