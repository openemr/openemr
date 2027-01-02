<?php

/**
 * Patient payment allocation calculations.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Shwetank Tomar <53561753+shwetanktomar@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Shwetank Tomar <53561753+shwetanktomar@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PaymentProcessing;

use UnexpectedValueException;

final class PatientPaymentAllocator
{
    /**
     * @return array{allocatedAmount: float, remainingAmount: float, remainingCopay: float}
     */
    public static function allocateLine(
        mixed $fee,
        mixed $copay,
        mixed $moneyGot,
        mixed $moneyAdjusted,
        mixed $paymentAmount,
    ): array {
        $fee = self::toFloat($fee);
        $copay = self::toFloat($copay);
        $moneyGot = self::toFloat($moneyGot);
        $moneyAdjusted = self::toFloat($moneyAdjusted);
        $paymentAmount = self::toFloat($paymentAmount);

        $remainder = $fee - $moneyGot - $moneyAdjusted;
        if ($copay < 0) {
            $remainder -= $copay;
            $copay = 0.0;
        } elseif ($copay > 0 && $remainder > 0) {
            $copayApplied = min($copay, $remainder);
            $remainder -= $copayApplied;
            $copay -= $copayApplied;
        }

        $allocatedAmount = 0.0;
        $balance = round($remainder, 2);
        $payment = round($paymentAmount, 2);
        if ($payment < 0 && $balance !== 0.0) {
            $allocatedAmount = $paymentAmount;
        } elseif ($payment > 0 && $balance > 0) {
            $allocatedAmount = min($remainder, $paymentAmount);
        }

        return [
            'allocatedAmount' => $allocatedAmount,
            'remainingAmount' => $paymentAmount - $allocatedAmount,
            'remainingCopay' => $copay,
        ];
    }

    private static function toFloat(mixed $value): float
    {
        if ($value === null) {
            return 0.0;
        }

        if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)) {
            throw new UnexpectedValueException('Payment allocation values must be numeric.');
        }

        return (float) $value;
    }
}
