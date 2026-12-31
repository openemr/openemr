<?php

/**
 * @package   OpenEMR
 * @author    ViSolve Inc <services@visolve.com>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2016 Visolve <services@visolve.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0059Denominator implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "NQF 0059 Denominator";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        // Same as IPP
        return true ;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0059Denominator::class, 'NQF_0059_Denominator');
