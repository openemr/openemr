<?php

/**
 * AMC 304b 2 STAGE2 Denominator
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
// Reporting period start and end date
// Prescription written for drugs requiring a prescription in order to be dispensed
// Denominator exclusion:
// Prescription written for controlled substance
// Generate and transmit permissible prescriptions electronically (other than controlled substances) queried for drug formulary).( AMC-2014:170.314(g)(1)/(2)-8 )

class Amc304b2Stg2Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304b_2_STG2 Denominator";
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
class_alias(Amc304b2Stg2Denominator::class, 'AMC_304b_2_STG2_Denominator');
