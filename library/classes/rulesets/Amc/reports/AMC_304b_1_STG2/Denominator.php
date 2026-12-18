<?php

/**
 * AMC 304b 1 STAGE2 Denominator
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
// Denominator:
// Reporting period start and end date
// Prescription written for drugs requiring a prescription in order to be dispensed(including controlled substance)
class AMC_304b_1_STG2_Denominator implements AmcFilterIF
{
    public function getTitle(): string
    {
        return "AMC_304b_1_STG2 Denominator";
    }

    public function test(AmcPatient $patient, $beginDate, $endDate): bool
    {
        return true;
    }
}
