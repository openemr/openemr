<?php

/**
 * AMC 314g_1_2_19 STAGE1
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class AMC_314g_1_2_19 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_314g_1_2_19";
    }

    public function getObjectToCount(): string
    {
        return "patients";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_314g_1_2_19_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_314g_1_2_19_Numerator();
    }
}
