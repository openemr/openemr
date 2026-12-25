<?php

/**
 * AMC 304i STAGE2 Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_304i_STG2_Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304i_STG2 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // this filtering is done in AbstractAmcReport::collectObjects().  See the transitions-out option

        //  (basically needs a referral within the report dates,
        //   which are already filtered for, so all the objects are a positive)
        return true;
    }
}
