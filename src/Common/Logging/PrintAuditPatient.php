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
 * A posted patient is recorded when it is the open chart, or when
 * this request may view the chart the print page named. A request
 * with no open chart does not take a patient id from the client.
 */
final class PrintAuditPatient
{
    public static function accept(int $sessionPid, int $postedPid, bool $mayViewChart): ?int
    {
        if ($postedPid < 1 || $sessionPid < 1) {
            return null;
        }
        if ($sessionPid === $postedPid) {
            return $postedPid;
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
            $canonical = ltrim($value, '0');
            $limit = (string) PHP_INT_MAX;
            if (
                $canonical === ''
                || strlen($canonical) > strlen($limit)
                || (strlen($canonical) === strlen($limit) && strcmp($canonical, $limit) > 0)
            ) {
                return 0;
            }

            return (int) $canonical;
        }

        return 0;
    }
}
