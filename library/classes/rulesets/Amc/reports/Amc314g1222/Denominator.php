<?php

/**
 * AMC 314g_1_2_22 STAGE1 Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @author  Brady Miller <brady.g.miller@gmail.com>
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @copyright Copyright (c) 2015 Brady Miller <brady.g.miller@gmail.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
class Amc314g1222Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_314g_1_2_22 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Seen by the EP
        //  (basically needs an Office Visit within the report dates)
        $options = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
        if (Helper::check(ClinicalType::ENCOUNTER, Encounter::ENC_OFF_VIS, $patient, $beginDate, $endDate, $options)) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc314g1222Denominator::class, 'AMC_314g_1_2_22_Denominator');
