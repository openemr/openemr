<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304b extends AbstractAmcReport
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
        return new Amc304bDenominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc304bNumerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304b::class, 'AMC_304b');
