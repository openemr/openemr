<?php

/**
 * AMC 302f 3 STAGE1 Denominator
 *
 * Copyright (C) 2015 Ensoftek, Inc
 *
 * LICENSE: This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://opensource.org/licenses/gpl-license.php>;.
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class AMC_302f_3_STG1_Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_302f_3_STG1 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        //Number of unique patients 3 years of age or older seen by the EP during the EHR reporting period (Effective through 2013 only)
        $options = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
        if (
            (Helper::checkAnyEncounter($patient, $beginDate, $endDate, $options)) &&
             ($patient->calculateAgeOnDate($endDate) >= 3)
        ) {
            return true;
        } else {
            return false;
        }
    }
}
