<?php

/**
 * AMC 314g_1_2_14 STAGE2
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @author  Brady Miller <brady.g.miller@gmail.com>
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @copyright Copyright (c) 2015 Brady Miller <brady.g.miller@gmail.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class Amc314g1214STG2 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_314g_1_2_14_STG2";
    }

    public function getObjectToCount(): string
    {
        return "patients";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new Amc314g1214Stg2Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc314g1214Stg2Numerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc314g1214STG2::class, 'AMC_314g_1_2_14_STG2');
