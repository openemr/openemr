<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302jNumerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302j Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Need a medication reconciliation completed.
        //  (so basically the completed element of the object can't be empty
        $sql = "SELECT amc_misc_data.map_id as `encounter`, amc_misc_data.date_completed as `completed`, form_encounter.date as `date` " .
        "FROM `amc_misc_data`, `form_encounter` " .
        "WHERE amc_misc_data.map_id = form_encounter.encounter " .
        "AND amc_misc_data.map_category = 'form_encounter' " .
        "AND amc_misc_data.amc_id = 'med_reconc_amc' " .
        "AND form_encounter.encounter = ?";
        $check = sqlQuery($sql, [$patient->object['encounter']]);
        if ($check['completed'] != "") {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302jNumerator::class, 'AMC_302j_Numerator');
