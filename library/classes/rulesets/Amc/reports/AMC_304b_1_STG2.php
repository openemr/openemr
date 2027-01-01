<?php

/**
 * AMC 304b 1 STAGE2
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class Amc304b1STG2 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304b_1_STG2";
    }

    public function getObjectToCount(): string
    {
        return "prescriptions";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new Amc304b1Stg2Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc304b1Stg2Numerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304b1STG2::class, 'AMC_304b_1_STG2');
