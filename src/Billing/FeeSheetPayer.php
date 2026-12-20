<?php

/**
 * The payer the Fee Sheet writes to the billing rows of a visit: the primary
 * policy in force on the date of the visit, by the same rule the Billing
 * Manager, the ledger and the claim use (getEffectiveInsurances()).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    doctorman <72957035+doctorman@users.noreply.github.com>
 * @copyright Copyright (c) 2026 doctorman <72957035+doctorman@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final class FeeSheetPayer
{
    /**
     * The insurance company id of the primary policy in force for the patient on
     * the visit date, or null when none is: no policy covers the day, the level
     * has no company ("Unassigned"), or the visit date can't be read.
     *
     * @param mixed      $pid       the patient id (getEffectiveInsurances() reads whole numbers only and gives no policies otherwise)
     * @param string     $visitDate the day of the visit: Y-m-d, or a DATETIME
     */
    public static function forVisit(mixed $pid, string $visitDate): ?string
    {
        return self::fromEffectiveInsurances(getEffectiveInsurances($pid, $visitDate));
    }

    /**
     * @param list<array<mixed>> $effectiveInsurances rows as getEffectiveInsurances() returns them, primary first
     */
    public static function fromEffectiveInsurances(array $effectiveInsurances): ?string
    {
        $primary = $effectiveInsurances[0] ?? null;
        if (!is_array($primary)) {
            return null;
        }
        $provider = $primary['provider'] ?? null;
        if (!is_int($provider) && !is_string($provider)) {
            return null;
        }
        $provider = trim((string) $provider);
        if ($provider === '' || !ctype_digit($provider) || (int) $provider === 0) {
            return null;
        }
        return $provider;
    }
}
