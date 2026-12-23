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
 * A whole patient id. A fractional id is not a patient, so the lock is skipped.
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
            $whole = (int) $pid;

            return ((float) $whole) === $pid ? $whole : 0;
        }
        if (!is_string($pid)) {
            return 0;
        }
        $pid = trim($pid);
        // MySQL coerces a leading plus, so the lock uses that same patient.
        if (str_starts_with($pid, '+')) {
            $pid = substr($pid, 1);
        }
        if ($pid !== '' && ctype_digit($pid)) {
            $value = (int) $pid;

            return $value > 0 ? $value : 0;
        }
        $dot = strpos($pid, '.');
        if ($dot === false) {
            return 0;
        }
        $wholeText = substr($pid, 0, $dot);
        $fraction = substr($pid, $dot + 1);
        if ($wholeText === '' || !ctype_digit($wholeText) || $fraction === '' || !ctype_digit($fraction)) {
            return 0;
        }
        if ((int) $fraction !== 0) {
            return 0;
        }
        $value = (int) $wholeText;

        return $value > 0 ? $value : 0;
    }
}
