<?php

/**
 * CQM NQF 0028(2014) Denominator
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf00282014Denominator implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "NQF 0028b Denominator";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        return true;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf00282014Denominator::class, 'NQF_0028_2014_Denominator');
