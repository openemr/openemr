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

class DiabetesDenominator implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Denominator";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        // TODO how to check for these medication types?
        $beginMinus2Years = strtotime('-2 year', strtotime((string) $beginDate));
        return Helper::checkMed(Medication::DISP_DIABETES, $patient, $beginMinus2Years, $endDate) ||
            Helper::checkMed(Medication::ORDER_DIABETES, $patient, $beginMinus2Years, $endDate) ||
            Helper::checkMed(Medication::ACTIVE_DIABETES, $patient, $beginMinus2Years, $endDate) ||
            ( Helper::checkDiagActive(Diagnosis::DIABETES, $patient, $beginMinus2Years, $endDate) &&
                ( Helper::checkEncounter(Encounter::ENC_ACUTE_INP_OR_ED, $patient, $beginDate, $endDate) ||
                  Helper::checkEncounter(Encounter::ENC_NONAC_INP_OUT_OR_OPTH, $patient, $beginDate, $endDate, [ Encounter::OPTION_ENCOUNTER_COUNT => 2 ]) ) );
    }
}
