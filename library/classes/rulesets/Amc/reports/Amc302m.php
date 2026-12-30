<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302m extends AbstractAmcReport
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
        return new Amc302mDenominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc302mNumerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302m::class, 'AMC_302m');
