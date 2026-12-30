<?php

/**
 * A claim control number (ICN) a payer gave an encounter on its 835 (CLP07).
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

final readonly class PayerClaimNumber
{
    public function __construct(
        public string $number,
        public string $payerName,
        public string $remitDate,
    ) {
    }

    /**
     * Every claim control number posted for the encounter, the most
     * recently posted first, each with the payer and date of its remit.
     * A number posted under more than one payer is listed once, with the
     * payer and date of its most recent posting.
     *
     * @return list<self>
     */
    public static function forEncounter(int $pid, int $encounter): array
    {
        $rows = QueryUtils::fetchRecords(
            "SELECT a.payer_claim_number, COALESCE(ic.name, '') AS payer_name, " .
            "MAX(COALESCE(s.check_date, a.post_date)) AS remit_date, MAX(a.post_time) AS posted " .
            "FROM ar_activity AS a " .
            "LEFT JOIN ar_session AS s ON s.session_id = a.session_id " .
            "LEFT JOIN insurance_companies AS ic ON ic.id = s.payer_id " .
            "WHERE a.pid = ? AND a.encounter = ? AND a.deleted IS NULL " .
            "AND a.payer_claim_number IS NOT NULL AND a.payer_claim_number != '' " .
            "GROUP BY a.payer_claim_number, payer_name " .
            "ORDER BY posted DESC, a.payer_claim_number, payer_name",
            [$pid, $encounter]
        );

        $numbers = [];
        foreach ($rows as $row) {
            $number = $row['payer_claim_number'] ?? null;
            if (!is_string($number) || trim($number) === '') {
                continue;
            }
            $number = trim($number);
            // The rows come newest first, so the first one seen for a number is the one kept.
            if (isset($numbers[$number])) {
                continue;
            }
            $payerName = $row['payer_name'] ?? '';
            $remitDate = $row['remit_date'] ?? '';
            $numbers[$number] = new self(
                $number,
                is_string($payerName) ? $payerName : '',
                is_string($remitDate) ? $remitDate : '',
            );
        }

        return array_values($numbers);
    }

    /**
     * The claim control number on the payer's most recently posted remit for
     * the encounter. Payments posted under a session for a different insurance
     * company are skipped, so a number from an insurance the patient has since
     * dropped is not returned.
     *
     * @param int $payerLevel 1 primary, 2 secondary, 3 tertiary
     * @param int $payerId    insurance_companies.id
     * @return string empty if no remit from this payer carried one
     */
    public static function latestFrom(int $pid, int $encounter, int $payerLevel, int $payerId): string
    {
        $icn = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT a.payer_claim_number
            FROM ar_activity AS a
            LEFT JOIN ar_session AS s ON a.session_id = s.session_id
            WHERE
                a.pid = ? AND a.encounter = ? AND a.payer_type = ?
                AND a.payer_claim_number IS NOT NULL AND a.payer_claim_number != ''
                AND a.deleted IS NULL AND COALESCE(s.payer_id, 0) IN (0, ?)
            ORDER BY a.post_time DESC, a.sequence_no DESC
            LIMIT 1
            SQL,
            'payer_claim_number',
            [$pid, $encounter, $payerLevel, $payerId]
        );

        return is_string($icn) ? trim($icn) : '';
    }
}
