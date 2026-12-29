<?php

/**
 * AMC 304b 2 STAGE2
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class AMC_304b_2_STG2 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304b_2_STG2";
    }

    public function getObjectToCount(): string
    {
        return "prescriptions";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_304b_2_STG2_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_304b_2_STG2_Numerator();
    }
}
