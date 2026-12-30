<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class NQF_0421_PopulationCriteria2 implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria 2";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new NQF_0421_InitialPatientPopulation2();
    }

    public function createNumerators(): CqmFilterIF
    {
        return new NQF_0421_Numerator2();
    }

    public function createDenominator(): CqmFilterIF
    {
        return new NQF_0421_Denominator();
    }

    public function createExclusion(): CqmFilterIF
    {
        return new NQF_0421_Exclusion();
    }

    public function createDenominatorException(): CqmFilterIF
    {
        return new ExceptionsNone();
    }
}
