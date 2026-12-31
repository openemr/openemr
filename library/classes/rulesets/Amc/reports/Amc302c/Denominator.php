<?php

/**
 * This file contains a function to keep track of which issues
 * types get modified.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302cDenominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302c Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Seen by the EP or admitted to the eligible hospitals or CAHs inpatient or emergency department (POS 21 or 23)
        //  (basically needs an encounter within the report dates)
        $options = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
        if (Helper::checkAnyEncounter($patient, $beginDate, $endDate, $options)) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302cDenominator::class, 'AMC_302c_Denominator');
