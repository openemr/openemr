<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304iNumerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304i Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Needs a summary send to place of referral.
        //  (so basically an amc element needs to exist)
        $amcElement = amcCollect('send_sum_amc', $patient->id, 'transactions', $patient->object['id']);
        if (!(empty($amcElement))) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304iNumerator::class, 'AMC_304i_Numerator');
