<?php

/**
 * AMC 302f STAGE2
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class AMC_302f_STG2 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_302f_STG2";
    }

    public function getObjectToCount(): string
    {
        return "patients";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_302f_STG2_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_302f_STG2_Numerator();
    }
}
