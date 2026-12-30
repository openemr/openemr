<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_302j extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_302j";
    }

    public function getObjectToCount(): string
    {
        return "transitions-in";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_302j_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_302j_Numerator();
    }
}
