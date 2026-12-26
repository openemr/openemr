<?php

/**
 * AMC 304d STAGE2 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_304d_STG2_Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304d_STG2 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Were sent an appropriate reminder during the EHR reporting period
        $result_query = sqlQuery("SELECT * FROM `patient_reminders` WHERE `pid`=? AND `date_sent`>=? AND `date_sent`<=?", [$patient->id,$beginDate,$endDate]);
        if (!(empty($result_query))) {
            return true;
        } else {
            return false;
        }
    }
}
