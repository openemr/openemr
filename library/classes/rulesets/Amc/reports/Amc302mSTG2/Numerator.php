<?php

/**
 * AMC 302m STAGE2 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
class Amc302mStg2Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302m_STG2 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Is patient provided patient specific education during the report period.
        // Check for any patient specific education instances.
        $item = sqlQuery("SELECT * FROM `amc_misc_data` as amc, `form_encounter` as enc " .
                         "WHERE enc.pid = amc.pid AND enc.pid = ? " .
                         "AND amc.map_category = 'form_encounter' " .
                         "AND enc.encounter = amc.map_id " .
                         "AND `amc_id` = 'patient_edu_amc' " .
                         "AND enc.date >= ? " .
                         "AND enc.date <= ?", [$patient->id,$beginDate,$endDate]);

        if (!(empty($item))) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302mStg2Numerator::class, 'AMC_302m_STG2_Numerator');
