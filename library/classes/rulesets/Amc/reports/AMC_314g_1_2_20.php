<?php

/**
 * AMC 314g_1_2_20 STAGE1
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc314g1220 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_314g_1_2_20";
    }

    public function getObjectToCount(): string
    {
        return "image_orders";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new Amc314g1220Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc314g1220Numerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc314g1220::class, 'AMC_314g_1_2_20');
