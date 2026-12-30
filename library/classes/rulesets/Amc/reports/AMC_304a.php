<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304a extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304a";
    }

    public function getObjectToCount(): string
    {
        return "patients";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new Amc304aDenominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc304aNumerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304a::class, 'AMC_304a');
