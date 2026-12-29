<?php

/**
 * AMC 304a 2 STAGE1
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_304a_2 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304a_2";
    }

    public function getObjectToCount(): string
    {
        return "cpoe_lab_orders";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_304a_2_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_304a_2_Numerator();
    }
}
