<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_302h extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_302h";
    }

    public function getObjectToCount(): string
    {
        return "lab_orders";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_302h_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_302h_Numerator();
    }
}
