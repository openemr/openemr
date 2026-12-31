<?php

/**
 * AMC 304i STAGE1 Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304iStg1Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304i_STG1 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        //  (basically needs a referral within the report dates,
        //   which are already filtered for, so all the objects are a positive)
        return true;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304iStg1Denominator::class, 'AMC_304i_STG1_Denominator');
