<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304bNumerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304b Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Need a prescription escribed.
        //  (so basically an amc element needs to exist)
        $amcElement = amcCollect('e_prescribe_amc', $patient->id, 'prescriptions', $patient->object['id']);
        if (!(empty($amcElement))) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304bNumerator::class, 'AMC_304b_Numerator');
