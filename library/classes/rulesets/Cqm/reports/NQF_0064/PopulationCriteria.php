<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class NQF_0064_PopulationCriteria implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new DiabetesInitialPatientPopulation();
    }

    public function createNumerators(): array
    {
        return [new NQF_0064_Numerator1(), new NQF_0064_Numerator2()];
    }

    public function createDenominator(): CqmFilterIF
    {
        return new DiabetesDenominator();
    }

    public function createExclusion(): CqmFilterIF
    {
        return new DiabetesExclusions();
    }

    public function createDenominatorException(): CqmFilterIF
    {
        return new ExceptionsNone();
    }
}
