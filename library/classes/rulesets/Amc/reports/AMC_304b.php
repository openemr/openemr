<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_304b extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304b";
    }

    public function getObjectToCount(): string
    {
        return "prescriptions";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_304b_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_304b_Numerator();
    }
}
