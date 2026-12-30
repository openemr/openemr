<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_304i extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304i";
    }

    public function getObjectToCount(): string
    {
        return "transitions-out";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_304i_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_304i_Numerator();
    }
}
