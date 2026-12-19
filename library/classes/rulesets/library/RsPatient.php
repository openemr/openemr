<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class RsPatient
{
    public $dob;

    public function __construct(public $id)
    {
        $this->dob = $this->get_DOB($this->id);
    }

    /* Function to get patient dob
     * @param $patient_id
     * @return (string) containing date of birth in the format "YYYY mm dd"
     */
    private function get_DOB($patient_id): string
    {
        $dob = getPatientData($patient_id, "DOB as TS_DOB");
        $dob = $dob['TS_DOB']; // MYSQL Date Format
        return $dob . ' 00:00:00';
    }

    public function calculateAgeOnDate($date)
    {
        $ageInfo = parseAgeInfo($this->dob, $date);
        return $ageInfo['age'];
    }
}
