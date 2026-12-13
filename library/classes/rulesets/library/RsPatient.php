<?php

// Copyright (C) 2011 Ken Chapple <ken@mi-squared.com>
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//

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
        if (!is_array($dob) || !isset($dob['TS_DOB']) || !is_string($dob['TS_DOB']) || $dob['TS_DOB'] === '') {
            throw new UnexpectedValueException("Unable to retrieve a valid date of birth for the requested patient");
        }

        return $dob['TS_DOB'] . ' 00:00:00';
    }

    public function calculateAgeOnDate($date)
    {
        $ageInfo = parseAgeInfo($this->dob, $date);
        return $ageInfo['age'];
    }
}
