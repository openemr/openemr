<?php

/**
 * AMC 304a_1 Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_304a_1_Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304a_1 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // MEASURE STAGE2: Radiology Order(s) Created checking
        return true;
    }
}
