<?php

/**
 * AMC 304b STAGE1 Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @author  Michael A. Smith <michael@opencoreemr.com>
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
// Denominator:
// Number of prescriptions written for drugs requiring a prescription in order to be
// dispensed other than controlled substances during the EHR reporting period

class Amc304bStg1Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304b_STG1 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Check if prescription is for a controlled substance
        $controlledSubstanceCheck = amcCollect('e_prescribe_cont_subst_amc', $patient->id, 'prescriptions', $patient->object['id']);
        // Exclude controlled substances
        // Include the prescription in the denominator only when it is not a controlled substance.
        return empty($controlledSubstanceCheck);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304bStg1Denominator::class, 'AMC_304b_STG1_Denominator');
