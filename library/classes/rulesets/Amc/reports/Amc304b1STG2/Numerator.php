<?php

/**
 * AMC 304b 1 STAGE2 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
// Generate and transmit permissible prescriptions electronically and queried for drug formulary.( AMC-2014:170.314(g)(1)/(2) 8 )

class Amc304b1Stg2Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304b_1_STG2 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        //The number of prescriptions in the denominator generated, queried for a drug formulary and transmitted electronically
        $eprescribe = amcCollect('e_prescribe_amc', $patient->id, 'prescriptions', $patient->object['id']);
        $checkformulary = amcCollect('e_prescribe_chk_formulary_amc', $patient->id, 'prescriptions', $patient->object['id']);
        if (!(empty($eprescribe)) && !(empty($checkformulary))) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304b1Stg2Numerator::class, 'AMC_304b_1_STG2_Numerator');
