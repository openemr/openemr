<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0038InitialPatientPopulation implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Initial Patient Population";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        // Rs_Patient characteristic: birth date (age) >=1 year and <2 years to capture all Rs_Patients who will reach 2 years during the 'measurement period';
        $age = $patient->calculateAgeOnDate($beginDate);
        return $age >= 1 &&
            $age < 2;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0038InitialPatientPopulation::class, 'NQF_0038_InitialPatientPopulation');
