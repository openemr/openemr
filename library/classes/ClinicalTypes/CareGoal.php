<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once('ClinicalType.php');

class CareGoal extends ClinicalType
{
    const FOLLOW_UP_PLAN_BMI_MGMT = 'flwup_bmi_mgmt';

    public function getListId(): string
    {
        return 'Clinical_Rules_Care_Goal_Types';
    }

    public function doPatientCheck(RsPatient $patient, $beginMeasurement = null, $endMeasurement = null, $options = null): bool
    {
        return true;
    }
}
