<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0041Denominator implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "NQF 0041 Denominator";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        $periodPlus89Days = date('Y-m-d 00:00:00', strtotime('+89 day', strtotime((string) $beginDate)));
        $periodMinus92Days = date('Y-m-d 00:00:00', strtotime('-92 day', strtotime((string) $endDate)));
        return Helper::checkEncounter(Encounter::ENC_INFLUENZA, $patient, $beginDate, $periodPlus89Days) ||
            Helper::checkEncounter(Encounter::ENC_INFLUENZA, $patient, $periodMinus92Days, $endDate);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0041Denominator::class, 'NQF_0041_Denominator');
