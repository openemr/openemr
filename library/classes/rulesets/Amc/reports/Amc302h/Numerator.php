<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302hNumerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302h Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate)
    {
        $procedure_order_id = $patient->object['procedure_order_id'];
        $sql =  "SELECT count(r.result) as cnt FROM procedure_result r " .
                "INNER JOIN procedure_report pr ON pr.procedure_report_id = r.procedure_report_id " .
                "INNER JOIN procedure_order po ON po.procedure_order_id = pr.procedure_order_id " .
                "WHERE r.result !=  '' " .
                "AND po.procedure_order_id = ?";
        $check = sqlQuery($sql, [$procedure_order_id]);
        return $check['cnt'];
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302hNumerator::class, 'AMC_302h_Numerator');
