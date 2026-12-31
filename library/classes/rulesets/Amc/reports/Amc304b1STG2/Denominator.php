<?php

/**
 * AMC 304b 1 STAGE2 Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
// Denominator:
// Reporting period start and end date
// Prescription written for drugs requiring a prescription in order to be dispensed(including controlled substance)
class Amc304b1Stg2Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304b_1_STG2 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        return true;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304b1Stg2Denominator::class, 'AMC_304b_1_STG2_Denominator');
