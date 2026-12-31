<?php

/**
 * CQM NQF 0013 Exclusion
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0013Exclusion implements CqmFilterIF
{
    // inlining this as there are two duplicate Procedure classes, originally came from library/classes/ClinicalTypes/Procedure.php
    const DIALYSIS_SERVICE = 'pro_dialysis_service';

    public function getTitle(): string
    {
        return "Exclusion";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        //Also exclude patients with a diagnosis of pregnancy during the measurement period.
        if (Helper::check(ClinicalType::DIAGNOSIS, Diagnosis::PREGNANCY, $patient, $beginDate, $beginDate)  || Helper::check(ClinicalType::DIAGNOSIS, Diagnosis::END_STAGE_RENAL_DISEASE, $patient, $beginDate, $beginDate) || Helper::check(ClinicalType::DIAGNOSIS, Diagnosis::CHRONIC_KIDNEY_DISEASE, $patient, $beginDate, $beginDate)) {
            return true;
        }

        $procedure_code = implode(',', Codes::lookup(self::DIALYSIS_SERVICE, 'SNOMED'));
        //Dialysis procedure exists exclude the patient
        $sql = "SELECT count(*) as cnt FROM procedure_order pr " .
               "INNER JOIN procedure_order_code prc ON pr.procedure_order_id = prc.procedure_order_id " .
               "WHERE pr.patient_id = ? " .
               "AND prc.procedure_code IN ($procedure_code) " .
               "AND (pr.date_ordered BETWEEN ? AND ?)";
        $check = sqlQuery($sql, [$patient->id, $beginDate, $endDate]);
        return $check['cnt'] > 0;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0013Exclusion::class, 'NQF_0013_Exclusion');
