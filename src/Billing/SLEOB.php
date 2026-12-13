<?php

/**
 * This class has various billing functions for posting charges and payments.
 *
 * @package OpenEMR
 * @author Rod Roark <rod@sunsetsystems.com>
 * @author Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2005-2009 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2018-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @link https://www.open-emr.org
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing;

use OpenEMR\Billing\EraPosting\UnseparatedClaimId;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\PaymentProcessing\Recorder;

class SLEOB
{
    // Try to figure out our invoice number (pid-encounter, as the claim has it) from the
    // claim ID and other stuff in the ERA.  This should be straightforward
    // except that some payers mangle the claim ID that we give them.
    // The fourth value is true when a claim ID without a separator fits more than one patient.
    //
    public static function slInvoiceNumber(&$out): array
    {
        $invnumber = $out['our_claim_id'];
        $atmp = preg_split('/[ -]/', (string) $invnumber);
        $partCount = count($atmp);

        $pid = 0;
        $encounter = 0;
        $ambiguous = false;
        if ($partCount == 2) {
            $pid = $atmp[0];
            $encounter = $atmp[1];
        } elseif ($partCount == 3) {
            $pid = $atmp[0];
            $brow = sqlQuery("SELECT encounter FROM billing WHERE " .
                "pid = ? AND encounter = ? AND activity = 1", [$pid, $atmp[1]]);

            $encounter = $brow['encounter'];
        } elseif ($partCount == 1) {
            // No separator: "223" is patient 2 encounter 23 as well as patient 22 encounter 3.
            $lname = $out['patient_lname'] ?? '';
            $fname = $out['patient_fname'] ?? '';
            $match = UnseparatedClaimId::resolve(
                is_scalar($invnumber) ? (string) $invnumber : '',
                is_string($lname) ? $lname : '',
                is_string($fname) ? $fname : '',
                self::lineControlNumbers($out)
            );
            $pid = $match->pid;
            $encounter = $match->encounter;
            $ambiguous = $match->ambiguous;
        }

        if ($pid && $encounter) {
            $invnumber = "$pid-$encounter";
        }

        return [$pid, $encounter, $invnumber, $ambiguous];
    }

    /**
     * The line item control numbers (REF*6R) of a claim: from the service lines as
     * ParseERA::parseERA() has them, or as a caller listed them.
     *
     * @return list<string>
     */
    private static function lineControlNumbers(mixed $out): array
    {
        if (!is_array($out)) {
            return [];
        }
        $numbers = [];
        $listed = $out['line_control_numbers'] ?? [];
        foreach (is_array($listed) ? $listed : [] as $number) {
            if (is_string($number) && $number !== '') {
                $numbers[] = $number;
            }
        }
        $lines = $out['svc'] ?? [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            $number = is_array($line) ? ($line['line_ctrl'] ?? null) : null;
            if (is_string($number) && $number !== '') {
                $numbers[] = $number;
            }
        }
        return $numbers;
    }

    // This gets a posting session ID.  If the payer ID is not 0 and a matching
    // session already exists, then its ID is returned.  Otherwise a new session
    // is created.
    //
    public static function arGetSession($payer_id, $reference, $check_date, $deposit_date = '', $pay_total = 0)
    {
        if (empty($deposit_date)) {
            $deposit_date = $check_date;
        }

        if ($payer_id) {
            $row = sqlQuery("SELECT session_id FROM ar_session WHERE " .
                "payer_id = ? AND reference = ? AND " .
                "check_date = ? AND deposit_date = ? " .
                "ORDER BY session_id DESC LIMIT 1", [$payer_id, $reference, $check_date, $deposit_date]);
            if (!empty($row['session_id'])) {
                return $row['session_id'];
            }
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        return sqlInsert("INSERT INTO ar_session ( " .
            "payer_id, user_id, reference, check_date, deposit_date, pay_total " .
            ") VALUES ( ?, ?, ?, ?, ?, ? )", [$payer_id, $session->get('authUserID'), $reference, $check_date, $deposit_date, $pay_total]);
    }

    //writing the check details to Session Table on ERA proxcessing
    public static function arPostSession($payer_id, $check_number, $check_date, $pay_total, $post_to_date, $deposit_date, $debug)
    {
        $query = "INSERT INTO ar_session( " .
            "payer_id,user_id,closed,reference,check_date,pay_total,post_to_date,deposit_date,patient_id,payment_type,adjustment_code,payment_method " .
            ") VALUES (?, ?, 0, ?, ?, ?, ? ,?, 0, 'insurance', 'insurance_payment', 'electronic')";
        if ($debug) {
            echo text($query) . "<br />\n";
        } else {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $sessionId = sqlInsert($query, [$payer_id, $session->get('authUserID'), 'ePay - ' . $check_number, $check_date, $pay_total, $post_to_date, $deposit_date]);
            return $sessionId;
        }
    }

    /**
     * Post a payment, new style.
     *
     * @param string $patient_id
     * @param string $encounter_id
     * @param string $session_id
     * @param string $amount
     * @param string $code
     * @param string $payer_type
     * @param string $memo,
     * @param string $codetype
     * @param ?string $date,
     * @param ?string $payer_claim_number
     * @deprecated Use \OpenEMR\PaymentProcessing\Recorder::recordActivity directly
     */
    public static function arPostPayment(
        $patient_id,
        $encounter_id,
        $session_id,
        $amount,
        $code,
        $payer_type,
        $memo,
        $codetype = '',
        $date = null,
        $payer_claim_number = null
    ): void {
        $codeonly = $code;
        $modifier = '';
        $tmp = strpos((string) $code, ':');
        if ($tmp) {
            $codeonly = substr((string) $code, 0, $tmp);
            $modifier = substr((string) $code, $tmp + 1);
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $recorder = new Recorder();
        $recorder->recordActivity([
            'patientId' => $patient_id,
            'encounterId' => $encounter_id,
            'codeType' => $codetype,
            'code' => $codeonly,
            'modifier' => $modifier,
            'payerType' => $payer_type,
            'postDate' => $date,
            'postUser' => $session->get('authUserID'),
            'sessionId' => $session_id,
            'memo' => $memo,
            'payAmount' => $amount,
            'adjustmentAmount' => '0.0',
            'payerClaimNumber' => $payer_claim_number,
        ]);
    }

    // Post a charge.  This is called only from sl_eob_process.php where
    // automated remittance processing can create a new service item.
    // Here we add it as an unauthorized item to the billing table.
    //
    public static function arPostCharge($patient_id, $encounter_id, $session_id, $amount, $units, $thisdate, $code, $description, $debug, $codetype = '')
    {
        /*****************************************************************
         * // Select an existing billing item as a template.
         * $row= sqlQuery("SELECT * FROM billing WHERE " .
         * "pid = '$patient_id' AND encounter = '$encounter_id' AND " .
         * "code_type = 'CPT4' AND activity = 1 " .
         * "ORDER BY id DESC LIMIT 1");
         * $this_authorized = 0;
         * $this_provider = 0;
         * if (!empty($row)) {
         * $this_authorized = $row['authorized'];
         * $this_provider = $row['provider_id'];
         * }
         *****************************************************************/

        if (empty($codetype)) {
            // default to CPT4 if empty, which is consistent with previous functionality.
            $codetype = "CPT4";
        }

        $codeonly = $code;
        $modifier = '';
        $tmp = strpos((string) $code, ':');
        if ($tmp) {
            $codeonly = substr((string) $code, 0, $tmp);
            $modifier = substr((string) $code, $tmp + 1);
        }

        BillingUtilities::addBilling(
            $encounter_id,
            $codetype,
            $codeonly,
            $description,
            $patient_id,
            0,
            0,
            $modifier,
            $units,
            $amount,
            '',
            ''
        );
    }

    /**
     * Post an adjustment, new style.
     *
     * @param string $patient_id
     * @param string $encounter_id
     * @param string $session_id
     * @param string $amount
     * @param string $code
     * @param string $payer_type
     * @param string $reason
     * @param string $codetype
     * @param ?string $payer_claim_number
     * @deprecated Use \OpenEMR\PaymentProcessing\Recorder::recordActivity directly
     */
    public static function arPostAdjustment($patient_id, $encounter_id, $session_id, $amount, $code, $payer_type, $reason, $codetype = '', $payer_claim_number = null)
    {
        $codeonly = $code;
        $modifier = '';
        $tmp = strpos((string) $code, ':');
        if ($tmp) {
            $codeonly = substr((string) $code, 0, $tmp);
            $modifier = substr((string) $code, $tmp + 1);
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $recorder = new Recorder();
        $recorder->recordActivity([
            'patientId' => $patient_id,
            'encounterId' => $encounter_id,
            'codeType' => $codetype,
            'code' => $codeonly,
            'modifier' => $modifier,
            'payerType' => $payer_type,
            'postUser' => $session->get('authUserID'),
            'sessionId' => $session_id,
            'payAmount' => '0.0',
            'adjustmentAmount' => $amount,
            'memo' => $reason,
            'payerClaimNumber' => $payer_claim_number,
        ]);
    }

    public static function arGetPayerID($patient_id, $date_of_service, $payer_type)
    {
        if ($payer_type < 1 || $payer_type > 3) {
            return 0;
        }

        $tmp = [1 => 'primary', 2 => 'secondary', 3 => 'tertiary'];
        $value = $tmp[$payer_type];
        $query = "SELECT provider FROM insurance_data WHERE " .
            "pid = ? AND type = ? AND (date <= ? OR date IS NULL) AND (date_end >= ? OR date_end IS NULL) " .
            "ORDER BY date DESC LIMIT 1";
        $nprow = sqlQuery($query, [$patient_id, $value, $date_of_service, $date_of_service]);
        if (empty($nprow)) {
            return 0;
        }

        return $nprow['provider'];
    }

    /**
     * An invoice's dunning count, as the statement list uses it: while any
     * insurance level is still open, minus the number of open levels (the
     * invoice is due from insurance); otherwise the number of statements
     * the patient has been sent. Open levels are checked whatever the
     * statement count, so an invoice moved back to insurance after a
     * statement (to rebill after a denial, say) is not due from the
     * patient until insurance is closed again.
     *
     * Deleting a payment lowers last_level_closed by one whatever it was, so
     * it can be below zero. That still means no level is closed.
     *
     * @param int $statementCount form_encounter.stmt_count
     * @param int $lastLevelClosed form_encounter.last_level_closed
     * @param int $payerCount insurance levels on file for the date of service (0-3)
     */
    public static function dunningCount(int $statementCount, int $lastLevelClosed, int $payerCount): int
    {
        $openLevels = $payerCount - max(0, $lastLevelClosed);
        return $openLevels > 0 ? -$openLevels : $statementCount;
    }

    /**
     * Make this invoice re-billable, new style: queue the claim for the next
     * insurance level's payer, or just reopen it when there is none.
     *
     * @return bool whether a payer was found to queue the claim for
     */
    public static function arSetupSecondary($patient_id, $encounter_id, $debug, $crossover = 0): bool
    {
        if ($crossover == 1) {
            //if claim forwarded setting a new status
            $status = 6;
        } else {
            $status = 1;
        }

        // Determine the next insurance level to be billed.
        $ferow = sqlQuery("SELECT date, last_level_billed " .
            "FROM form_encounter WHERE " .
            "pid = ? AND encounter = ?", [$patient_id, $encounter_id]);
        $date_of_service = substr((string) $ferow['date'], 0, 10);
        $new_payer_type = 0 + $ferow['last_level_billed'];
        if ($new_payer_type < 3 && !empty($ferow['last_level_billed']) || $new_payer_type == 0) {
            ++$new_payer_type;
        }

        $new_payer_id = self::arGetPayerID($patient_id, $date_of_service, $new_payer_type);

        if ($new_payer_id) {
            // Queue up the claim.
            if (!$debug) {
                BillingUtilities::updateClaim(true, $patient_id, $encounter_id, $new_payer_id, $new_payer_type, $status, 5, '', 'hcfa', '', $crossover);
            }
        } else {
            // Just reopen the claim.
            if (!$debug) {
                BillingUtilities::updateClaim(true, $patient_id, $encounter_id, -1, -1, $status, 0, '', '', '', $crossover);
            }
        }

        return (bool) $new_payer_id;
    }
}
