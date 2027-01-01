<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304dDenominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304d Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // All unique patients with age greater than or equal to 65
        //   or less than or equal to 5 at the end report date.
        if (
            ($patient->calculateAgeOnDate($endDate) >= 65) ||
             ($patient->calculateAgeOnDate($endDate) <= 5)
        ) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304dDenominator::class, 'AMC_304d_Denominator');
