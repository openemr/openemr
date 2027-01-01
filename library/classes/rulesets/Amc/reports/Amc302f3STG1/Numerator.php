<?php

/**
 * AMC 302f 3 STAGE1 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302f3Stg1Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302f_3_STG1 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        //The number of patients in the denominator who have entries of BP as structured data (Effective 2013 onward for providers for whom height and weight is out of scope of practice)
        if (
            (exist_database_item($patient->id, 'form_vitals', 'bps', 'gt', '0', 'ge', 1, '', '', $endDate)) &&
              (exist_database_item($patient->id, 'form_vitals', 'bpd', 'gt', '0', 'ge', 1, '', '', $endDate))
        ) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302f3Stg1Numerator::class, 'AMC_302f_3_STG1_Numerator');
