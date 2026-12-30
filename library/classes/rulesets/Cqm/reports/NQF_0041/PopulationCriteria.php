<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class NQF_0041_PopulationCriteria implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new NQF_0041_InitialPatientPopulation();
    }

    public function createNumerators(): CqmFilterIF
    {
        return new NQF_0041_Numerator();
    }

    public function createDenominator(): CqmFilterIF
    {
        return new NQF_0041_Denominator();
    }

    public function createExclusion(): CqmFilterIF
    {
        return new NQF_0041_Exclusions();
    }

    public function createDenominatorException(): CqmFilterIF
    {
        return new ExceptionsNone();
    }
}
