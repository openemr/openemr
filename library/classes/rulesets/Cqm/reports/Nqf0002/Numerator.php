<?php

/**
 * CQM NQF 0002 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0002Numerator implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Numerator";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {

        //Group A Streptococcus Test Array
        $strep_test_code = "'" . implode("','", Codes::lookup(LabResult::STREPTOCOCCUS_TEST, 'LOINC')) . "'";

        //Patients who were tested for Streptococcus A during the same encounter that the antibiotic was prescribed, Encounter category should be office visit.
        $query = "SELECT count(*) as cnt FROM form_encounter fe " .
                 "INNER JOIN openemr_postcalendar_categories opc ON fe.pc_catid = opc.pc_catid " .
                 "INNER JOIN procedure_order po ON po.encounter_id = fe.encounter " .
                 "INNER JOIN procedure_order_code pc ON po.procedure_order_id = pc.procedure_order_id " .
                 "INNER JOIN procedure_report pr on pr.procedure_order_id = po.procedure_order_id " .
                 "INNER JOIN procedure_result pres on pres.procedure_report_id = pr.procedure_report_id " .
                 "WHERE opc.pc_catname = 'Office Visit' AND fe.pid = ? AND (fe.date BETWEEN ? AND  ? ) " .
                 " AND pres.result_code in ($strep_test_code) AND ( DATEDIFF(po.date_ordered,fe.date) between 0 and 3 or DATEDIFF(fe.date,po.date_ordered) between 0 and 3)";

        $check = sqlQuery($query, [$patient->id, $beginDate, $endDate]);
        if ($check['cnt'] > 0) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0002Numerator::class, 'NQF_0002_Numerator');
