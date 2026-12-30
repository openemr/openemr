<?php

/**
 * AMC 304i STAGE1
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class Amc304iSTG1 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304i_STG1";
    }

    public function getObjectToCount(): string
    {
        return "transitions-out";
    }

    public function createDenominator(): AmcFilterIF
    {
        return new Amc304iStg1Denominator();
    }

    public function createNumerator(): AmcFilterIF
    {
        return new Amc304iStg1Numerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304iSTG1::class, 'AMC_304i_STG1');
