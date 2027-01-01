<?php

/**
 * AMC 302f STAGE2 Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302fStg2Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302f_STG2 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate)
    {
        // If height/length, weight, and blood pressure (all) within scope of practice:
        // Number of unique patients seen by the EP during the EHR reporting period
        if (
            (exist_database_item($patient->id, 'form_vitals', 'height', 'gt', '0', 'ge', 1, '', '', $endDate)) &&
             (exist_database_item($patient->id, 'form_vitals', 'weight', 'gt', '0', 'ge', 1, '', '', $endDate)) &&
             (exist_database_item($patient->id, 'form_vitals', 'bps', 'gt', '0', 'ge', 1, '', '', $endDate)) &&
             (exist_database_item($patient->id, 'form_vitals', 'bpd', 'gt', '0', 'ge', 1, '', '', $endDate))
        ) {
            $options = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
            if (Helper::checkAnyEncounter($patient, $beginDate, $endDate, $options)) {
                return true;
            } else {
                return false;
            }
        } elseif (
            (exist_database_item($patient->id, 'form_vitals', 'height', 'gt', '0', 'ge', 1, '', '', $endDate)) &&
                (exist_database_item($patient->id, 'form_vitals', 'weight', 'gt', '0', 'ge', 1, '', '', $endDate))
        ) {
            // If height/length and weight (only) within scope of practice:
            // Number of unique patients seen by the EP during the EHR reporting period
            $options = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
            if (Helper::checkAnyEncounter($patient, $beginDate, $endDate, $options)) {
                return true;
            } else {
                return false;
            }
        } elseif (
            (exist_database_item($patient->id, 'form_vitals', 'bps', 'gt', '0', 'ge', 1, '', '', $endDate)) &&
                 (exist_database_item($patient->id, 'form_vitals', 'bpd', 'gt', '0', 'ge', 1, '', '', $endDate))
        ) {
            // If blood pressure (only) within scope of practice:
            // Number of unique patients 3 years of age or older seen by the EP during the EHR reporting period.
            $options = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
            if (
                (Helper::checkAnyEncounter($patient, $beginDate, $endDate, $options)) &&
                 ($patient->calculateAgeOnDate($endDate) >= 3)
            ) {
                return true;
            } else {
                return false;
            }
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302fStg2Denominator::class, 'AMC_302f_STG2_Denominator');
