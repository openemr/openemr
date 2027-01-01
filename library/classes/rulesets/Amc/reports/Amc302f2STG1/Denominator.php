<?php

/**
 * AMC 302f 2 STAGE1 Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302f2Stg1Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302f_2_STG1 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        //Number of unique patients seen by the EP during the EHR reporting period
        $options = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
        if (Helper::checkAnyEncounter($patient, $beginDate, $endDate, $options)) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302f2Stg1Denominator::class, 'AMC_302f_2_STG1_Denominator');
