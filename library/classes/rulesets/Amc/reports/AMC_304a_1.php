<?php

/**
 * AMC 304a 1 STAGE1
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class AMC_304a_1 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304a_1";
    }

    public function getObjectToCount(): string
    {
        return "lab_radiology";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_304a_1_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_304a_1_Numerator();
    }
}
