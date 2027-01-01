<?php

/**
 * CQM NQF 0038(2014) Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf00382014Denominator implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Denominator";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        $oneEncounter = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
        return Helper::check(ClinicalType::ENCOUNTER, Encounter::ENC_OUT_PCP_OBGYN, $patient, $beginDate, $endDate, $oneEncounter);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf00382014Denominator::class, 'NQF_0038_2014_Denominator');
