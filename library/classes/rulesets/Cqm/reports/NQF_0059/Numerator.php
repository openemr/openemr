<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class NQF_0059_Numerator implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Numerator";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        $range = new Range(8, Range::POS_INF);
        $options = [ LabResult::OPTION_RANGE => $range ];
        return (bool) Helper::checkLab(LabResult::HB1AC_TEST, $patient, $beginDate, $endDate, $options);
    }
}
