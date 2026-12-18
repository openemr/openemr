<?php

/**
 * CQM NQF 0028(2014) Population Criteria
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

class NQF_0028_2014_PopulationCriteria implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new NQF_0028_2014_InitialPatientPopulation();
    }

    public function createNumerators(): CqmFilterIF
    {
        return new NQF_0028_2014_Numerator();
    }

    public function createDenominator(): CqmFilterIF
    {
        return new NQF_0028_2014_Denominator();
    }

    public function createExclusion(): CqmFilterIF
    {
        return new ExclusionsNone();
    }

    public function createDenominatorException(): CqmFilterIF
    {
        return new NQF_0028_2014_DenominatorException();
    }
}
