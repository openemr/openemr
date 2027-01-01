<?php

/**
 * @package   OpenEMR
 * @author    ViSolve Inc <services@visolve.com>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2016 Visolve <services@visolve.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0059InitialPatientPopulation implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Initial Patient Population";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        $age = $patient->calculateAgeOnDate($beginDate);
        if ($age >= 18 && $age < 75 && Helper::check(ClinicalType::ENCOUNTER, Encounter::ENC_OFF_VIS, $patient, $beginDate, $endDate)) {
            $diabetes_codes = [];
            foreach (Codes::lookup(Diagnosis::DIABETES, 'SNOMED-CT') as $code) {
                $diabetes_codes[] = "SNOMED-CT:" . $code;
            }

            $diabetes_codes = "'" . implode("','", $diabetes_codes) . "'";

            $query = "select count(*) cnt from form_encounter fe " .
                     "inner join lists l on ( l.type='medical_problem' and l.pid = fe.pid )" .
                     "where fe.pid = ? and fe.date between ? and ? " .
                     "and l.diagnosis in ($diabetes_codes) and (l.begdate < ? or (l.begdate between ? and ? )) and (l.enddate is null or l.enddate > ? )";

            $sql = sqlQuery($query, [$patient->id,$beginDate,$endDate,$beginDate,$beginDate,$endDate,$endDate]);
            return $sql['cnt'] > 0;
        }

        return false;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0059InitialPatientPopulation::class, 'NQF_0059_InitialPatientPopulation');
