<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class NQF_0024_Numerator2 implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Numerator 2";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        //if ( Helper::check( ClinicalType::COMMUNICATION, Communication::COUNS_NUTRITION, $patient, $beginDate, $endDate ) ) {
        //    return true;
        //}

        $nutrition = sqlQuery("SELECT * FROM `rule_patient_data` " .
                              "WHERE `category`='act_cat_edu' AND `item`='act_nutrition' AND `complete`='YES' " .
                              "AND `pid`=? AND `date`>=? AND `date`<=?", [$patient->id,$beginDate,$endDate]);
        return is_array($nutrition);
    }
}
