<?php

/**
 * AMC 304h STAGE2 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304hStg2Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304h_STG2 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        //The number of office visits in the denominator where the patient or a patient authorized Representative is provided a clinical summary of their visit within 1 Business day.
        $amcElement = amcCollect('provide_sum_pat_amc', $patient->id, 'form_encounter', $patient->object['encounter']);
        if (!(empty($amcElement))) {
            $daysDifference = businessDaysDifference(date("Y-m-d", strtotime((string) $patient->object['date'])), date("Y-m-d", strtotime((string) $amcElement['date_completed'])));
            if ($daysDifference < 2) {
                return true;
            }
        }

        return false;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304hStg2Numerator::class, 'AMC_304h_STG2_Numerator');
