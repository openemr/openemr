<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0041Exclusions implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "NQF 0041 Exclusions";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        $encDates = Helper::fetchEncounterDates(Encounter::ENC_INFLUENZA, $patient);
        foreach ($encDates as $encDate) {
            if (
                Helper::checkAllergy(Allergy::EGGS, $patient, $encDate, $encDate) ||
                Helper::checkAllergy(Allergy::INFLUENZA_IMMUN, $patient, $encDate, $encDate) ||
                Helper::checkMed(Medication::ADVERSE_EVT_FLU_IMMUN, $patient, $encDate, $encDate) ||
                Helper::checkMed(Medication::INTOLERANCE_FLU_IMMUN, $patient, $encDate, $encDate) ||
                Helper::checkMed(Medication::NO_INFLUENZA_CONTRADICTION, $patient, $encDate, $encDate) ||
                Helper::checkMed(Medication::NO_INFLUENZA_DECLINED, $patient, $encDate, $encDate) ||
                Helper::checkMed(Medication::NO_INFLUENZA_PATIENT, $patient, $encDate, $encDate) ||
                Helper::checkMed(Medication::NO_INFLUENZA_MEDICAL, $patient, $encDate, $encDate) ||
                Helper::checkMed(Medication::NO_INFLUENZA_SYSTEM, $patient, $encDate, $encDate) ||
                Helper::checkDiagActive(Diagnosis::INFLUENZA_IMMUN_CONTRADICT, $patient, $encDate, $encDate)
            ) {
                return true;
            }
        }

        return false;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0041Exclusions::class, 'NQF_0041_Exclusions');
