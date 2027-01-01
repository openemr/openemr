<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304aDenominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304a Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // All unique patients seen by the EP or admitted to the eligible
        // hospital’s or CAH’s inpatient or emergency department (POS 21 or 23)
        // Also need at least one medication on the med list.
        //  (basically needs an encounter within the report dates and medications
        //   entered by the endDate)
        $sql = "SELECT drug,1 as cpoe_stat " .
                       "FROM `prescriptions` " .
                       "WHERE `patient_id` = ? " .
                       "AND `date_added` BETWEEN ? AND ? " .
                       "UNION " .
                       "SELECT title as drug,0 as cpoe_stat " .
                       "FROM lists l " .
                       "where l.type = 'medication' " .
                       "AND l.pid = ? " .
                       "AND l.date >= ? and l.date <= ? ";
        $check = sqlQuery($sql, [$patient->id,$beginDate,$endDate,$patient->id,$beginDate,$endDate]);
        $options = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
        if (
            (Helper::checkAnyEncounter($patient, $beginDate, $endDate, $options)) &&
            !(empty($check))
        ) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304aDenominator::class, 'AMC_304a_Denominator');
