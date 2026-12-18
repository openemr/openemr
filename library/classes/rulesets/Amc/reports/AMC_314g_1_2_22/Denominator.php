<?php

/**
 * AMC 314g_1_2_22 STAGE1 Denominator
 *
 * Copyright (C) 2015 Ensoftek, Inc
 * Copyright (C) 2015 Brady Miller <brady.g.miller@gmail.com>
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
 * @author  Brady Miller <brady.g.miller@gmail.com>
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
class AMC_314g_1_2_22_Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_314g_1_2_22 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        // Seen by the EP
        //  (basically needs an Office Visit within the report dates)
        $options = [ Encounter::OPTION_ENCOUNTER_COUNT => 1 ];
        if (Helper::check(ClinicalType::ENCOUNTER, Encounter::ENC_OFF_VIS, $patient, $beginDate, $endDate, $options)) {
            return true;
        } else {
            return false;
        }
    }
}
