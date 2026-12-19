<?php

/**
 * AMC 314g_1_2_19 STAGE1 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_314g_1_2_19_Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_314g_1_2_19 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        //Secure electronic message received by EP using secure electronic messaging function of CEHRT
        $smQry = "SELECT  * FROM `pnotes` WHERE `user` = ? AND `date` >= ? AND `date` <= ?";
        $check = sqlQuery($smQry, [$patient->id, $beginDate, $endDate]);
        if (!(empty($check))) {
            return true;
        } else {
            return false;
        }
    }
}
