<?php

/**
 * AMC 304d STAGE2
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class Amc304dSTG2 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304d_STG2";
    }

    public function getObjectToCount(): string
    {
        return "patients";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new Amc304dStg2Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc304dStg2Numerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304dSTG2::class, 'AMC_304d_STG2');
