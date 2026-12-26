<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_304g_Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304g Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Simply need to have the patient portal allowed.
        // TO DO: THIS ASSUMES THAT THERE IS A FUNCTIONING PATIENT PORTAL
        $check = sqlQuery("SELECT `allow_patient_portal` FROM `patient_data` WHERE `pid`=?", [$patient->id]);
        if ($check['allow_patient_portal'] == "YES") {
            return true;
        } else {
            return false;
        }
    }
}
