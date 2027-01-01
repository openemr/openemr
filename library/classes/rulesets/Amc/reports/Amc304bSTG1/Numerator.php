<?php

/**
 * AMC 304b STAGE1 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304bStg1Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304b_STG1 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // The number of prescriptions in the denominator transmitted electronically.
        $amcElement = amcCollect('e_prescribe_amc', $patient->id, 'prescriptions', $patient->object['id']);
        if (!(empty($amcElement))) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304bStg1Numerator::class, 'AMC_304b_STG1_Numerator');
