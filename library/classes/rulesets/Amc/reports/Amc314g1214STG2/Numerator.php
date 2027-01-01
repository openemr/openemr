<?php

/**
 * AMC 314g_1_2_14 STAGE2 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc314g1214Stg2Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_314g_1_2_14_STG2 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Need to meet following criteria:
        //  -Offsite patient portal is turned on.
        //  -Patient permits having access to the patient portal.
        //  -Patient has an account on the offsite patient portal.

        // This now always returns false since there is no offsite patient portal
        //  TODO - For MU3, will need to use onsite patient portal mechanism
        return false;

        $portal_permission = sqlQuery("SELECT `allow_patient_portal` FROM `patient_data` WHERE pid = ?", [$patient->id]);
        if ($portal_permission['allow_patient_portal'] != "YES") {
            return false;
        }

        // Note below query will break if run since patient_access_offsite no longer exists
        //  (will never get here since returning false above)
        $portalQry = "SELECT count(*) as cnt FROM `patient_access_offsite` WHERE pid=?";
        $check = sqlQuery($portalQry, [$patient->id]);
        if ($check['cnt'] > 0) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc314g1214Stg2Numerator::class, 'AMC_314g_1_2_14_STG2_Numerator');
