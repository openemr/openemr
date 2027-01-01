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

class Amc302jDenominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302j Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        //  (basically needs a transition-in within the report dates,
        //   which are already filtered for, so all the objects are a positive)
        return true;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc302jDenominator::class, 'AMC_302j_Denominator');
