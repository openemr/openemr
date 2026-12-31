<?php

/**
 * AMC 302f 1 STAGE1 Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302f1Stg1Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302f_1_STG1 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        //Number of unique patients 2 years of age or older seen by the EP during the EHR reporting period (Effective through 2013 only)
        $options = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
        if (
            (Helper::checkAnyEncounter($patient, $beginDate, $endDate, $options)) &&
             ($patient->calculateAgeOnDate($endDate) >= 2)
        ) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302f1Stg1Denominator::class, 'AMC_302f_1_STG1_Denominator');
