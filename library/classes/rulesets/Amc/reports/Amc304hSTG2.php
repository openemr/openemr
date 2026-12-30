<?php

/**
 * AMC 304h STAGE2
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @author  Brady Miller <brady.g.miller@gmail.com>
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @copyright Copyright (c) 2015 Brady Miller <brady.g.miller@gmail.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304hSTG2 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304h_STG2";
    }

    public function getObjectToCount(): string
    {
        return "encounters_office_visit";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new Amc304hStg2Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc304hStg2Numerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304hSTG2::class, 'AMC_304h_STG2');
