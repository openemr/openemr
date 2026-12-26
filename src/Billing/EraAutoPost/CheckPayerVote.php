<?php

/**
 * The insurance company an ERA check is posted for, from its claims' coverage.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\EraAutoPost;

use OpenEMR\Billing\EraPosting\ClaimPayment;
use OpenEMR\Billing\EraPosting\ClaimPosting;
use OpenEMR\Billing\EraPosting\LineControlNumbers;
use OpenEMR\Billing\SLEOB;
use OpenEMR\Common\Database\QueryUtils;

final class CheckPayerVote
{
    /**
     * The insurance company most of the claims have at the level the payer processed them
     * at, on their date of service, or '' when no claim could be matched to one.
     *
     * @param list<ClaimPayment> $claims
     */
    public static function payerFor(array $claims): string
    {
        $votes = [];
        foreach ($claims as $claim) {
            // A reversal's status does not say which level it was paid at.
            if ($claim->claimStatusCode === '22') {
                continue;
            }
            $key = [
                'our_claim_id' => $claim->ourClaimId,
                'patient_lname' => $claim->patientLastName,
                'patient_fname' => $claim->patientFirstName,
                'line_control_numbers' => $claim->lineControlNumbers(),
            ];
            [$pid, $encounter] = SLEOB::slInvoiceNumber($key);
            if (!is_numeric($pid) || (int) $pid <= 0 || !is_numeric($encounter) || (int) $encounter <= 0) {
                continue;
            }
            // A claim whose lines are another patient's says nothing about this check's payer.
            if (LineControlNumbers::nameAnotherClaim($claim->lineControlNumbers(), (int) $pid, (int) $encounter)) {
                continue;
            }
            $serviceDate = ClaimPosting::parseDate($claim->serviceDate);
            if ($serviceDate === '') {
                $encounterDate = QueryUtils::fetchSingleValue(
                    'SELECT `date` FROM `form_encounter` WHERE `pid` = ? AND `encounter` = ?',
                    'date',
                    [(int) $pid, (int) $encounter]
                );
                $serviceDate = is_string($encounterDate) ? substr($encounterDate, 0, 10) : '';
            }
            $payer = SLEOB::arGetPayerID((int) $pid, $serviceDate, ClaimPosting::levelFor($claim->claimStatusCode));
            if (is_numeric($payer) && (int) $payer > 0) {
                $votes[(int) $payer] = ($votes[(int) $payer] ?? 0) + 1;
            }
        }
        if ($votes === []) {
            return '';
        }
        // Most claims first; among equals the lowest id, so a second look gives the same answer.
        ksort($votes);
        arsort($votes);
        return (string) array_key_first($votes);
    }
}
