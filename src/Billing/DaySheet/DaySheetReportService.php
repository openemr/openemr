<?php

/**
 * Loads and orders the rows of the day sheet end-of-day report (moved here from
 * library/daysheet.inc.php).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Terry Hill <terry@lillysystems.com>
 * @copyright Copyright (c) 2014-2015 Terry Hill <terry@lillysystems.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\DaySheet;

use OpenEMR\Billing\BillingReport;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

final class DaySheetReportService
{
    /**
     * The charges, then the patient payments, then the insurance payments, for the Billing Manager
     * search criteria of the current request. Only the date and user criteria limit the payments.
     *
     * Moved from library/daysheet.inc.php (getBillsBetweendayReport).
     *
     * @param string $codeType LIKE pattern for the code type of the charges; payments are not limited by it
     * @return list<array<mixed>>
     */
    public static function fetchRows(string $codeType): array
    {
        // Reads the criteria from the request and leaves the conditions, already escaped, in globals.
        BillingReport::generateTheQueryPart(true);
        $globals = OEGlobalsBag::getInstance();
        $encounterCriteria = $globals->getString('query_part');
        $paymentCriteria = $globals->getString('query_part_day');
        $authorizedCriteria = $globals->getString('auth');
        $billedCriteria = $globals->getString('billstring');

        $charges = QueryUtils::fetchRecords(
            "SELECT distinct form_encounter.pid AS enc_pid, form_encounter.date AS enc_date, concat(lname, ' ', fname) as 'fulname', lname as 'last', fname as 'first', " .
            "form_encounter.encounter AS enc_encounter, form_encounter.provider_id AS enc_provider_id, billing.* , date(billing.date) as date  " .
            "FROM form_encounter " .
            "LEFT OUTER JOIN billing ON " .
            "billing.encounter = form_encounter.encounter AND " .
            "billing.pid = form_encounter.pid AND " .
            "billing.code_type LIKE ? AND " .
            "billing.activity = 1 " .
            "LEFT OUTER JOIN patient_data ON patient_data.pid = form_encounter.pid " .
            "LEFT OUTER JOIN claims on claims.patient_id = form_encounter.pid and claims.encounter_id = form_encounter.encounter " .
            "LEFT OUTER JOIN insurance_data on insurance_data.pid = form_encounter.pid and insurance_data.type = 'primary' " .
            "WHERE 1=1 $encounterCriteria AND billing.fee!=0 $authorizedCriteria $billedCriteria " .
            "ORDER BY  fulname ASC, date ASC, pid ",
            [$codeType]
        );

        $patientPayments = QueryUtils::fetchRecords(
            "SELECT ar_activity.pid as pid, 'Patient Payment' AS code_type, ar_activity.pay_amount AS pat_code, date(ar_activity.post_time) AS date," .
            "ar_activity.encounter AS encounter_ar, concat(lname, ' ', fname) as 'fulname', lname as 'last', fname as 'first', ar_activity.payer_type AS payer," .
            "ar_activity.session_id AS sesid, ar_activity.account_code AS paytype, ar_activity.post_user AS user, ar_activity.memo AS reason," .
            "ar_activity.adj_amount AS pat_adjust_dollar, providerid as 'provider_id' " .
            "FROM ar_activity LEFT OUTER JOIN patient_data ON patient_data.pid = ar_activity.pid " .
            "WHERE ar_activity.deleted IS NULL $paymentCriteria AND payer_type = 0 ORDER BY fulname ASC, date ASC, pid"
        );

        $insurancePayments = QueryUtils::fetchRecords(
            "SELECT ar_activity.pid as pid, 'Insurance Payment' AS code_type, ar_activity.pay_amount AS ins_code, date(ar_activity.post_time) AS date," .
            "ar_activity.encounter AS encounter_ar, concat(lname, ' ', fname) as 'fulname', lname as 'last', fname as 'first', ar_activity.payer_type AS payer," .
            "ar_activity.session_id AS sesid, ar_activity.account_code AS paytype, ar_activity.post_user AS user, ar_activity.memo AS reason," .
            "ar_activity.adj_amount AS ins_adjust_dollar, providerid as 'provider_id' " .
            "FROM ar_activity LEFT OUTER JOIN patient_data ON patient_data.pid = ar_activity.pid " .
            "WHERE ar_activity.deleted IS NULL $paymentCriteria AND payer_type != 0 ORDER BY fulname ASC, date ASC, pid"
        );

        return [...$charges, ...$patientPayments, ...$insurancePayments];
    }

    /**
     * Groups the rows by $indexColumn and puts the groups in natural order of $sortColumn. Rows of
     * one group keep their order, and the group sorts by the value in its last row.
     *
     * Moved from library/daysheet.inc.php (array_natsort). As there, a descending sort is a plain
     * one, not a natural one.
     *
     * @param array<array<mixed>> $rows
     * @return list<array<mixed>>
     */
    public static function sortGroups(array $rows, string $indexColumn, string $sortColumn, bool $descending = false): array
    {
        $groups = [];
        $sortValues = [];
        foreach ($rows as $row) {
            $index = $row[$indexColumn] ?? null;
            // The key PHP itself would use for the value.
            $key = match (true) {
                is_int($index), is_string($index) => $index,
                is_float($index), is_bool($index) => (int) $index,
                default => '',
            };
            $sortValue = $row[$sortColumn] ?? null;
            $groups[$key][] = $row;
            $sortValues[$key] = is_scalar($sortValue) ? (string) $sortValue : '';
        }

        natsort($sortValues);
        if ($descending) {
            arsort($sortValues);
        }

        return array_merge(...array_map(static fn (int|string $key): array => $groups[$key], array_keys($sortValues)));
    }
}
