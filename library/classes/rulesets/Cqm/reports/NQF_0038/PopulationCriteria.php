<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class NQF_0038_PopulationCriteria implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new NQF_0038_InitialPatientPopulation();
    }

    public function createNumerators(): array
    {
        return [
            new NQF_0038_Numerator1(),
            new NQF_0038_Numerator2(),
            new NQF_0038_Numerator3(),
            new NQF_0038_Numerator4(),
            new NQF_0038_Numerator5(),
            new NQF_0038_Numerator6(),
            new NQF_0038_Numerator7(),
            new NQF_0038_Numerator8(),
            new NQF_0038_Numerator9(),
            new NQF_0038_Numerator10(),
            new NQF_0038_Numerator11(),
            new NQF_0038_Numerator12(),
        ];
    }

    public function createDenominator(): CqmFilterIF
    {
        return new NQF_0038_Denominator();
    }

    public function createExclusion(): CqmFilterIF
    {
        return new ExclusionsNone();
    }

    public function createDenominatorException(): CqmFilterIF
    {
        return new ExceptionsNone();
    }
}
