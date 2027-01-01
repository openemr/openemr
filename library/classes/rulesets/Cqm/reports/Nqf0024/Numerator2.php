<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0024Numerator2 implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Numerator 2";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        $nutrition = sqlQuery("SELECT * FROM `rule_patient_data` " .
                              "WHERE `category`='act_cat_edu' AND `item`='act_nutrition' AND `complete`='YES' " .
                              "AND `pid`=? AND `date`>=? AND `date`<=?", [$patient->id,$beginDate,$endDate]);
        return is_array($nutrition);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0024Numerator2::class, 'NQF_0024_Numerator2');
