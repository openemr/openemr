<?php

/**
 * AMC 302m STAGE2
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class Amc302mSTG2 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_302m_STG2";
    }

    public function getObjectToCount(): string
    {
        return "patients";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new Amc302mStg2Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc302mStg2Numerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302mSTG2::class, 'AMC_302m_STG2');
