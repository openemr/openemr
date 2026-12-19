<?php

/**
 * AMC 304a_3 Denominator
 *
 * Copyright (C) 2015 Ensoftek, Inc
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_304a_3_Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304a_3 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // MEASURE STAGE2: Medication Order(s) Check
        $options = [ ];
        return Helper::checkAnyEncounter($patient, $beginDate, $endDate, $options);
    }
}
