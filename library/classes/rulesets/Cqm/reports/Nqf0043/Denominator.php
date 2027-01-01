<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0043Denominator implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Denominator";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        $endMinus1Year = date('Y-m-d 00:00:00', strtotime('-1 year', strtotime((string) $endDate)));
        return Helper::checkEncounter(Encounter::ENC_OUTPATIENT, $patient, $endMinus1Year, $endDate);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0043Denominator::class, 'NQF_0043_Denominator');
