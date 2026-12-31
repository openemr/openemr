<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0024Numerator3 implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Numerator 3";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        $exercise = sqlQuery("SELECT * FROM `rule_patient_data` " .
                             "WHERE `category`='act_cat_edu' AND `item`='act_exercise' AND `complete`='YES' " .
                             "AND `pid`=? AND `date`>=? AND `date`<=?", [$patient->id,$beginDate,$endDate]);
        return is_array($exercise);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0024Numerator3::class, 'NQF_0024_Numerator3');
