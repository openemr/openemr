<?php

/**
 * AMC 304h 1 STAGE2 Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_304h_STG2_Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304h_STG2 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        //  (basically needs a encounter within the report dates,
        //   which are already filtered for, so all the objects are a positive)
        return true;
    }
}
