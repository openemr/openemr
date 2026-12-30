<?php

/**
 * AMC 304a 3 STAGE1
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class Amc304a3 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304a_3";
    }

    public function getObjectToCount(): string
    {
           return "med_orders";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new Amc304a3Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc304a3Numerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304a3::class, 'AMC_304a_3');
