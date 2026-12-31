<?php

/**
 * AMC 314g_1_2_20 STAGE1 Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Amc314g1220Denominator implements AmcFilterIF
{
    //
    // Still TODO
    // AMC MU2 TODO :
    //    In this case want a counter that lists the orders.
    //    Likely best to use labs-radiology counter or could do:
    //    Then can screen for the imaging orders in the denominator screening.
    //
    public function getTitle(): string
    {
        return "AMC_314g_1_2_20 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        return true;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc314g1220Denominator::class, 'AMC_314g_1_2_20_Denominator');
