<?php

/**
 * Splits a Patient Checkout payment into its copay part and the rest.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use OpenEMR\Common\Database\QueryUtils;

final class CheckoutPaymentSplit
{
    /**
     * The copay still owed for a visit.
     *
     * @param mixed $policyCopay the copay stored on the primary policy; empty or not a number means none
     * @param float $copayPaid   what has already been posted to the visit as copay
     */
    public static function copayOwed(mixed $policyCopay, float $copayPaid): float
    {
        if (!is_numeric($policyCopay)) {
            return 0.0;
        }

        return max(0, self::cents((float) $policyCopay) - self::cents($copayPaid)) / 100.0;
    }

    /**
     * The copay still owed for a visit: the copay of the primary policy in effect on the visit date,
     * less what has already been posted to the visit as copay. Null when no policy was in effect.
     * The caller must have loaded library/patient.inc.php.
     */
    public static function copayOwedForVisit(mixed $patientId, mixed $encounter): ?float
    {
        $visitDate = QueryUtils::fetchSingleValue(
            'SELECT date FROM form_encounter WHERE pid = ? AND encounter = ?',
            'date',
            [$patientId, $encounter]
        );
        if (!is_string($visitDate)) {
            return null;
        }
        $policy = getEffectiveInsurances($patientId, substr($visitDate, 0, 10))[0] ?? null;
        if (!is_array($policy) || in_array($policy['provider'] ?? null, [null, '', '0', 0], true)) {
            return null;
        }
        // getPatientCopay() returns the copay already paid as a negative number.
        $copayPosted = BillingUtilities::getPatientCopay($patientId, $encounter);

        return self::copayOwed($policy['copay'] ?? null, is_numeric($copayPosted) ? -$copayPosted : 0.0);
    }

    /**
     * The part of a payment up to the copay still owed is the copay; the rest is a patient payment.
     *
     * @return array{copay: float, rest: float}
     */
    public static function split(float $amount, float $copayOwed): array
    {
        $total = max(0, self::cents($amount));
        $copay = min($total, max(0, self::cents($copayOwed)));

        return ['copay' => $copay / 100.0, 'rest' => ($total - $copay) / 100.0];
    }

    private static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}
