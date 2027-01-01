<?php

/**
 * CQM NQF 0384 Initial Patient Population
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0384InitialPatientPopulation implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Initial Patient Population";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        $cancerCheckQry = "SELECT count(*) as cnt FROM form_encounter fe " .
                          "INNER JOIN openemr_postcalendar_categories opc ON fe.pc_catid = opc.pc_catid " .
                          "INNER JOIN lists l ON fe.pid = l.pid AND l.type = 'medical_problem' AND (l.diagnosis LIKE '%ICD9:153%' OR l.diagnosis LIKE '%ICD10:C18%' OR l.diagnosis LIKE '%ICD9:185%' OR l.diagnosis LIKE '%ICD10:C61%') " .
                          "WHERE opc.pc_catname = 'Office Visit' " .
                          "AND fe.pid = ? " .
                          "AND fe.date BETWEEN ? AND ? ";
        $check_cancer = sqlQuery($cancerCheckQry, [$patient->id, $beginDate, $endDate]);
        if ($check_cancer['cnt'] > 0) {
            return true;
        } else {
            $radiotheraphyQry = "SELECT count(*) as cnt FROM form_encounter fe " .
                                "INNER JOIN openemr_postcalendar_categories opc ON fe.pc_catid = opc.pc_catid " .
                                "INNER JOIN procedure_order pr ON  fe.encounter = pr.encounter_id " .
                                "INNER JOIN procedure_order_code prc ON pr.procedure_order_id = prc.procedure_order_id " .
                                "WHERE opc.pc_catname = 'Office Visit' " .
                                "AND (fe.date BETWEEN ? AND ?) " .
                                "AND fe.pid = ? " .
                                "AND prc.procedure_code = '77427' ";
            $check_radiotheraphy = sqlQuery($radiotheraphyQry, [ $beginDate, $endDate, $patient->id]);
            if ($check_radiotheraphy['cnt'] > 0) {
                return true;
            } else {
                return false;
            }
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0384InitialPatientPopulation::class, 'NQF_0384_InitialPatientPopulation');
