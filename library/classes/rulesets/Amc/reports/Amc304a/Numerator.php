<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304aNumerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304a Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Simply need a prescription within the report dates.
        $check = sqlQuery("SELECT * FROM `prescriptions` WHERE `patient_id`=? AND `date_added`>=? AND `date_added`<=? AND erx_source = 1", [$patient->id,$beginDate,$endDate]);
        if (!empty($check)) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304aNumerator::class, 'AMC_304a_Numerator');
