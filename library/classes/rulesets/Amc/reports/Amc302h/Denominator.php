<?php

/**
 * This file contains a function to keep track of which issues
 * types get modified.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc302hDenominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302h Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // All labs within report date, which have already been collected
        return true;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302hDenominator::class, 'AMC_302h_Denominator');
