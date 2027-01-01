<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0024InitialPatientPopulation3 implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Initial Patient Population 3";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        // filter for Patient characteristic: birth date� (age) >=2 and <=16 years
        $age = intval($patient->calculateAgeOnDate($beginDate));
        return $age >= 12 && $age < 17  && Helper::check(ClinicalType::ENCOUNTER, Encounter::ENC_OUTPATIENT, $patient, $beginDate, $endDate, 1);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0024InitialPatientPopulation3::class, 'NQF_0024_InitialPatientPopulation3');
