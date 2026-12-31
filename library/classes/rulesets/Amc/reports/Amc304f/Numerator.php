<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304fNumerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304f Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // For all record request need to be completed within three business days
        $amcResults = sqlStatement("SELECT * FROM `amc_misc_data` WHERE `amc_id`=? AND `pid`=? AND `date_created`>=? AND `date_created`<=?", ['provide_rec_pat_amc',$patient->id,$beginDate,$endDate]);

        while ($res = sqlFetchArray($amcResults)) {
            if (empty($res['date_completed'])) {
                // Records requested but not given
                return false;
            }

            $businessDaysDifference = businessDaysDifference(date("Y-m-d", strtotime((string) $res['date_created'])), date("Y-m-d", strtotime((string) $res['date_completed'])));
            if ($businessDaysDifference > 3) {
                // Records not given within 3 business days of request
                return false;
            }
        }

        // All requested records for patient were given within 3 business days
        return true;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304fNumerator::class, 'AMC_304f_Numerator');
