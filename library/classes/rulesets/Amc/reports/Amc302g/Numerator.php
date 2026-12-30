<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302gNumerator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302g Numerator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Is smoking status recorded as structured data before the end date of the report
        if (exist_lifestyle_item($patient->id, 'tobacco', '', $endDate)) {
            return true;
        } else {
            return false;
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302gNumerator::class, 'AMC_302g_Numerator');
