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

class Amc304fDenominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304f Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // All unique patients seen by the EP or admitted to the eligible
        // hospital’s or CAH’s inpatient or emergency department (POS 21 or 23)
        // Also need to have requested their records.
        //  (basically needs an encounter within the report dates and to have requested their
        //   records within the report dates)
        $amccheck =  sqlQuery("SELECT * FROM `amc_misc_data` WHERE `amc_id`=? AND `pid`=? AND `date_created`>=? AND `date_created`<=?", ['provide_rec_pat_amc',$patient->id,$beginDate,$endDate]);
        $options = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
        if (
            (Helper::checkAnyEncounter($patient, $beginDate, $endDate, $options)) &&
             !(empty($amccheck))
        ) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304fDenominator::class, 'AMC_304f_Denominator');
