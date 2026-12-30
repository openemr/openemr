<?php

/**
 * AMC 302f 2 STAGE1 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302f2Stg1Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302f_2_STG1 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        //The number of patients in the denominator who have entries of height/length and weight recorded as structured data (Effective 2013 onward for providers for whom blood pressure is out of scope of practice)
        if (
            (exist_database_item($patient->id, 'form_vitals', 'height', 'gt', '0', 'ge', 1, '', '', $endDate)) &&
             (exist_database_item($patient->id, 'form_vitals', 'weight', 'gt', '0', 'ge', 1, '', '', $endDate))
        ) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302f2Stg1Numerator::class, 'AMC_302f_2_STG1_Numerator');
