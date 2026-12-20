<?php

/**
 * AMC 304i STAGE1
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class AMC_304i_STG1 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304i_STG1";
    }

    public function getObjectToCount(): string
    {
        return "transitions-out";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_304i_STG1_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_304i_STG1_Numerator();
    }
}
