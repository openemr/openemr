<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0043InitialPatientPopulation implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Initial Patient Population";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        return $patient->calculateAgeOnDate($beginDate) >= 65 && (Helper::checkEncounter(Encounter::ENC_OUTPATIENT, $patient, $beginDate, $endDate));
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0043InitialPatientPopulation::class, 'NQF_0043_InitialPatientPopulation');
