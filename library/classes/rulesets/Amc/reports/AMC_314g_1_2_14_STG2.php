<?php

/**
 * AMC 314g_1_2_14 STAGE2
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @author  Brady Miller <brady.g.miller@gmail.com>
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @copyright Copyright (c) 2015 Brady Miller <brady.g.miller@gmail.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class AMC_314g_1_2_14_STG2 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_314g_1_2_14_STG2";
    }

    public function getObjectToCount(): string
    {
        return "patients";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_314g_1_2_14_STG2_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_314g_1_2_14_STG2_Numerator();
    }
}
