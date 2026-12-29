<?php

/**
 * AMC 304h STAGE2
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @author  Brady Miller <brady.g.miller@gmail.com>
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @copyright Copyright (c) 2015 Brady Miller <brady.g.miller@gmail.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_304h_STG2 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304h_STG2";
    }

    public function getObjectToCount(): string
    {
        return "encounters_office_visit";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_304h_STG2_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_304h_STG2_Numerator();
    }
}
