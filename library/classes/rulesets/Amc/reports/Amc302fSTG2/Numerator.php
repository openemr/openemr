<?php

/**
 * AMC 302f STAGE2 Numerator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302fStg2Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302f_STG2 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        if (
            ( ($patient->calculateAgeOnDate($endDate) >= 3) &&
              (exist_database_item($patient->id, 'form_vitals', 'bps', 'gt', '0', 'ge', 1, '', '', $endDate)) &&
              (exist_database_item($patient->id, 'form_vitals', 'bpd', 'gt', '0', 'ge', 1, '', '', $endDate)) &&
              (exist_database_item($patient->id, 'form_vitals', 'height', 'gt', '0', 'ge', 1, '', '', $endDate)) &&
              (exist_database_item($patient->id, 'form_vitals', 'weight', 'gt', '0', 'ge', 1, '', '', $endDate))
            ) ||
            ( ($patient->calculateAgeOnDate($endDate) < 3) &&
             (exist_database_item($patient->id, 'form_vitals', 'height', 'gt', '0', 'ge', 1, '', '', $endDate)) &&
             (exist_database_item($patient->id, 'form_vitals', 'weight', 'gt', '0', 'ge', 1, '', '', $endDate))
            )
        ) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302fStg2Numerator::class, 'AMC_302f_STG2_Numerator');
