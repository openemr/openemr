<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304cNumerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304c Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // have demographics recorded as structured data
        //  Need preferred language, gender, race, ethnicity, date of birth.
        if (
            (exist_database_item($patient->id, 'patient_data', 'language', '', '', 'ge', 1)) &&
             (exist_database_item($patient->id, 'patient_data', 'sex', '', '', 'ge', 1)) &&
             (exist_database_item($patient->id, 'patient_data', 'race', '', '', 'ge', 1)) &&
             (exist_database_item($patient->id, 'patient_data', 'ethnicity', '', '', 'ge', 1)) &&
             (exist_database_item($patient->id, 'patient_data', 'DOB', '', '', 'ge', 1))
        ) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304cNumerator::class, 'AMC_304c_Numerator');
