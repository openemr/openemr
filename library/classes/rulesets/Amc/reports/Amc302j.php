<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302j extends AbstractAmcReport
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
        return new Amc302jDenominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc302jNumerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302j::class, 'AMC_302j');
