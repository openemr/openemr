<?php

/**
 * The patient a print audit row may name.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging;

/**
 * A posted patient is recorded only when it is the session patient,
 * or when no session patient is set and this request may view that chart.
 * The session patient is left as it was.
 */
final class PrintAuditPatient
{
    public static function accept(int $sessionPid, int $postedPid, bool $mayViewChart): ?int
    {
        if ($postedPid < 1) {
            return null;
        }
        if ($sessionPid > 0) {
            return $sessionPid === $postedPid ? $postedPid : null;
        }
        if (!$mayViewChart) {
            return null;
        }

        return $postedPid;
    }

    /**
     * A missing or empty posted id is zero. The print log still records
     * the event. A positive id is checked by accept().
     */
    public static function postedId(mixed $value): int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : 0;
        }
        if (is_string($value) && ctype_digit($value)) {
            $number = (int) $value;
            return $number > 0 ? $number : 0;
        }

        return 0;
    }
}
