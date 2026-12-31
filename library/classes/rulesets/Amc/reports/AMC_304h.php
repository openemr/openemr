<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304h extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304h";
    }

    public function getObjectToCount(): string
    {
        return "encounters_office_visit";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new Amc304hDenominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc304hNumerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304h::class, 'AMC_304h');
