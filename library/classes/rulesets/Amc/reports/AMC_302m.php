<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_302m extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_302m";
    }

    public function getObjectToCount(): string
    {
        return "patients";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new AMC_302m_Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new AMC_302m_Numerator();
    }
}
