<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0059Numerator implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Numerator";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        $range = new Range(8, Range::POS_INF);
        $options = [ LabResult::OPTION_RANGE => $range ];
        return Helper::checkLab(LabResult::HB1AC_TEST, $patient, $beginDate, $endDate, $options);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0059Numerator::class, 'NQF_0059_Numerator');
