<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304gDenominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304g Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // All unique patients seen by the EP or admitted to the eligible
        // hospital’s or CAH’s inpatient or emergency department (POS 21 or 23)
        //  (basically needs an encounter within the report dates)
        $options = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
        if ((Helper::checkAnyEncounter($patient, $beginDate, $endDate, $options))) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304gDenominator::class, 'AMC_304g_Denominator');
