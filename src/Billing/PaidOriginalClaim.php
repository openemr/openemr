<?php

/**
 * A payer's earlier payment on an encounter that is about to be billed to it again.
 *
 * A fee sheet corrected after the payer paid has to go back as a replacement (or the paid
 * claim be voided): sent as an original it is processed as a new claim, and what the payer
 * paid on the first one stands. A claim the payer only denied is left alone, as sending
 * that one again as an original is routine.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use OpenEMR\Common\Database\QueryUtils;

final readonly class PaidOriginalClaim
{
    /**
     * @param string $payerName   the insurance company's name
     * @param string $claimNumber the payer's number for the claim it paid, empty if no remit carried one
     */
    public function __construct(
        public string $payerName,
        public string $claimNumber,
    ) {
    }

    /**
     * The payer's payment on the encounter, if what it paid less what it took back is above
     * zero. Payments posted under a session for a different insurance company are not counted.
     * Null for Medicare Part B, which takes no replacement claim.
     *
     * @param int $payerLevel 1 primary, 2 secondary, 3 tertiary
     * @param int $payerId    insurance_companies.id
     */
    public static function find(int $pid, int $encounter, int $payerLevel, int $payerId): ?self
    {
        if ($payerLevel < 1 || $payerId < 1) {
            return null;
        }

        $paid = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT COALESCE(SUM(a.pay_amount), 0) AS paid
            FROM ar_activity AS a
            LEFT JOIN ar_session AS s ON a.session_id = s.session_id
            WHERE
                a.pid = ? AND a.encounter = ? AND a.payer_type = ? AND a.deleted IS NULL
                AND COALESCE(s.payer_id, 0) IN (0, ?)
            SQL,
            'paid',
            [$pid, $encounter, $payerLevel, $payerId]
        );
        if (!is_numeric($paid) || (float) $paid <= 0.0) {
            return null;
        }

        $payer = QueryUtils::querySingleRow(
            <<<'SQL'
            SELECT
                ic.name,
                t.claim_type
            FROM insurance_companies AS ic
            LEFT JOIN insurance_type_codes AS t ON t.id = ic.ins_type_code
            WHERE ic.id = ?
            SQL,
            [$payerId]
        );
        $payer = is_array($payer) ? $payer : [];
        // Medicare Part B takes no replacement claim: a line it denied goes back as a new claim.
        if (($payer['claim_type'] ?? null) === 'MB') {
            return null;
        }
        $name = $payer['name'] ?? null;

        return new self(
            is_string($name) ? trim($name) : '',
            PayerClaimNumber::latestFrom($pid, $encounter, $payerLevel, $payerId),
        );
    }

    /**
     * The line for the claim generation log, which is not translated.
     */
    public function logLine(): string
    {
        $payer = $this->payerName !== '' ? "'" . $this->payerName . "'" : 'The payer';
        $claim = $this->claimNumber !== '' ? ' as claim ' . $this->claimNumber : '';

        return '*** ' . $payer . ' has already paid on this encounter' . $claim
            . ' and it is going out as an original claim, not a replacement.';
    }

    /**
     * The payment already made by the payer an encounter in the Billing Manager is about to be
     * billed to: the one its payer dropdown opens on. Null when none of the encounter's charges
     * is unbilled, and once Misc Billing Options marks the claim a replacement or void.
     *
     * The row is the first of the encounter's billing lines as the search sorted them, so its
     * own billed flag does not speak for the encounter: a charge added beside billed ones is
     * unbilled while the row shown first may not be.
     *
     * @param array<mixed> $row         the encounter's billing row
     * @param array<mixed> $insurances  the patient's insurances on the date of service, primary first
     * @param int          $levelClosed form_encounter.last_level_closed
     */
    public static function forBillingManagerRow(array $row, array $insurances, int $levelClosed): ?self
    {
        $pid = $row['enc_pid'] ?? null;
        $encounter = $row['enc_encounter'] ?? null;
        $lineId = $row['id'] ?? null;
        if (
            !is_numeric($pid) || !is_numeric($encounter)
            || !is_numeric($lineId) || (int) $lineId < 1
            || !self::hasUnbilledCharge((int) $pid, (int) $encounter)
        ) {
            return null;
        }

        // The form the claim reads (Claim::getMiscBillingOptions()), whoever saved it.
        $replacement = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT mbo.replacement_claim
            FROM forms
            JOIN form_misc_billing_options AS mbo ON mbo.id = forms.form_id
            WHERE
                forms.pid = ?
                AND forms.encounter = ?
                AND forms.deleted = 0
                AND forms.formdir = 'misc_billing_options'
            ORDER BY forms.date
            LIMIT 1
            SQL,
            'replacement_claim',
            [(int) $pid, (int) $encounter]
        );
        if (is_numeric($replacement) && (int) $replacement !== 0) {
            return null;
        }

        // The dropdown opens on the level being billed, or on the first payer when there is no such level.
        $insurances = array_values($insurances);
        $index = (count($insurances) > 1 && isset($insurances[$levelClosed])) ? $levelClosed : 0;
        $insurance = $insurances[$index] ?? null;
        $payerId = is_array($insurance) ? ($insurance['provider'] ?? null) : null;
        if (!is_numeric($payerId)) {
            return null;
        }

        return self::find((int) $pid, (int) $encounter, $index + 1, (int) $payerId);
    }

    /**
     * Whether any of the encounter's charges is waiting to be billed.
     */
    private static function hasUnbilledCharge(int $pid, int $encounter): bool
    {
        return QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT 1
            FROM billing
            WHERE
                pid = ?
                AND encounter = ?
                AND activity = 1
                AND billed = 0
                AND code_type != 'COPAY'
            LIMIT 1
            SQL,
            [$pid, $encounter]
        ) !== [];
    }

    /**
     * The warning for the encounter's row in the Billing Manager.
     */
    public function rowWarning(): string
    {
        if ($this->claimNumber === '') {
            return sprintf(
                xl('%s has already paid on this visit. Billed to it as it is, the visit goes out as a new claim. To correct the paid claim, set Replacement or Void in MBO.'),
                $this->payerName
            );
        }

        return sprintf(
            xl('%1$s has already paid on this visit as claim %2$s. Billed to it as it is, the visit goes out as a new claim. To correct the paid claim, set Replacement or Void in MBO.'),
            $this->payerName,
            $this->claimNumber
        );
    }
}
