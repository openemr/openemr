<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0024Denominator implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Denominator";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        // Same as IPP
        return true ;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0024Denominator::class, 'NQF_0024_Denominator');
