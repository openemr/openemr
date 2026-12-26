<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class NQF_0024_PopulationCriteria2 implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria 2";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new NQF_0024_InitialPatientPopulation2();
    }

    public function createNumerators(): array
    {
        $nums = [];
        $nums[] = new NQF_0024_Numerator1();
        $nums[] = new NQF_0024_Numerator2();
        $nums[] = new NQF_0024_Numerator3();
        return $nums;
    }

    public function createDenominator(): CqmFilterIF
    {
        return new NQF_0024_Denominator();
    }

    public function createExclusion(): CqmFilterIF
    {
        return new NQF_0024_Exclusion();
    }

    public function createDenominatorException(): CqmFilterIF
    {
        return new ExceptionsNone();
    }
}
