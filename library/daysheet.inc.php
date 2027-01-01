<?php

/**
 * Deprecated delegators, kept for code outside OpenEMR that still calls these functions. The bodies
 * live in DaySheetReportService; see the migration tracker, openemr/openemr#11674.
 *
 * @package OpenEMR
 * @author Terry Hill <terry@lillysystems.com>
 * @link https://www.open-emr.org
 * @copyright Copyright (c) 2014-2015 Terry Hill <terry@lillysystems.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\Deprecation;
use OpenEMR\Billing\DaySheet\DaySheetReportService;

/**
 * Naturally sorts an array by the column $strSortBy and returns the sorted array.
 *
 * @param $aryData Array containing data to sort
 * @param $strIndex Name of column to use as an index
 * @param $strSortBy Column to sort the array by
 * @param $strSortType String containing either asc or desc [default to asc]
 *
 * @deprecated since 8.7.0; use OpenEMR\Billing\DaySheet\DaySheetReportService::sortGroups().
 *             Nothing in OpenEMR calls it. Scheduled for removal no earlier than 8.8.0.
 */
function array_natsort($aryData, $strIndex, $strSortBy, $strSortType = false)
{
    Deprecation::emit('array_natsort() is deprecated; use ' . DaySheetReportService::class . '::sortGroups().');
    //    if the parameters are invalid
    if (!is_array($aryData) || !$strIndex || !$strSortBy || !is_scalar($strIndex) || !is_scalar($strSortBy)) {
        //    return the array
        return $aryData;
    }

    return DaySheetReportService::sortGroups(array_filter($aryData, is_array(...)), (string) $strIndex, (string) $strSortBy, $strSortType == "desc");
}

/**
 * Returns the rows of the day sheet report, or false when there are none.
 *
 * @deprecated since 8.7.0; use OpenEMR\Billing\DaySheet\DaySheetReportService::fetchRows(), which
 *             returns an empty array when there are none. Nothing in OpenEMR calls it. Scheduled for
 *             removal no earlier than 8.8.0.
 */
function getBillsBetweendayReport(
    $code_type,
    $cols = "id,date,pid,code_type,code,user,authorized,x12_partner_id"
) {
    Deprecation::emit('getBillsBetweendayReport() is deprecated; use ' . DaySheetReportService::class . '::fetchRows().');
    $rows = DaySheetReportService::fetchRows(is_scalar($code_type) ? (string) $code_type : '');

    return $rows === [] ? false : $rows;
}
