<?php

/**
 * AMC 302f 4 STAGE1
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class Amc302f4STG1 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_302f_4_STG1";
    }

    public function getObjectToCount(): string
    {
        return "patients";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new Amc302f4Stg1Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc302f4Stg1Numerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302f4STG1::class, 'AMC_302f_4_STG1');
