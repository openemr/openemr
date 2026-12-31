<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0038Numerator2 implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Numerator 2";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        return Immunizations::checkIpv($patient, $beginDate, $endDate);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0038Numerator2::class, 'NQF_0038_Numerator2');
