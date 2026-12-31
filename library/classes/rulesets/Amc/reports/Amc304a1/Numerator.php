<?php

/**
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc304a1Numerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304a_1 Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // MEASURE STAGE2: Radiology Order(s) Created CPOE
        if (isset($patient->object['history_order']) && $patient->object['history_order'] == '0') {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304a1Numerator::class, 'AMC_304a_1_Numerator');
