<?php

/**
 * The clinical information box of a printed lab requisition.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

final readonly class RequisitionClinicalInformation
{
    /**
     * Prints the clinical history even when the order has PAP answers. PAP
     * answers take over the box's heading, so the history then gets its own label.
     *
     * @param string $historyHtml Clinical history, already escaped
     * @param string $papAnswerRows Table rows of PAP answers, already escaped
     */
    public static function tableRows(string $historyHtml, string $papAnswerRows): string
    {
        if ($papAnswerRows === '') {
            return '<tr><td style="width:36%;text-align:right;">' . $historyHtml . '</td><td style="width:64%;padding-left:8px;">&nbsp;</td></tr>';
        }
        if (trim($historyHtml) === '') {
            return $papAnswerRows;
        }
        return '<tr><td style="width:36%;text-align:right;">Clinical Information:</td><td style="width:64%;padding-left:8px;">' . $historyHtml . '</td></tr>' . $papAnswerRows;
    }
}
