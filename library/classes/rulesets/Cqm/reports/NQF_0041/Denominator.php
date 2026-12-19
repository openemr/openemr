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

class NQF_0041_Denominator implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "NQF 0041 Denominator";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        $periodPlus89Days = date('Y-m-d 00:00:00', strtotime('+89 day', strtotime((string) $beginDate)));
        $periodMinus92Days = date('Y-m-d 00:00:00', strtotime('-92 day', strtotime((string) $endDate)));
        return Helper::checkEncounter(Encounter::ENC_INFLUENZA, $patient, $beginDate, $periodPlus89Days) ||
            Helper::checkEncounter(Encounter::ENC_INFLUENZA, $patient, $periodMinus92Days, $endDate);
    }
}
