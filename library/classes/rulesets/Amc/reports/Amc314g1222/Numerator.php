<?php

/**
 * AMC 314g_1_2_22 STAGE1 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
class Amc314g1222Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_314g_1_2_22 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        $encQry = "SELECT * FROM forms f " .
                  "INNER JOIN form_encounter fe ON f.encounter = fe.encounter " .
                  "WHERE  f.formdir != 'newpatient' AND f.deleted = 0 AND f.pid = ? AND (f.date BETWEEN ? AND ?) ";

        $check = sqlQuery($encQry, [$patient->id, $beginDate, $endDate]);
        if (!(empty($check))) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc314g1222Numerator::class, 'AMC_314g_1_2_22_Numerator');
