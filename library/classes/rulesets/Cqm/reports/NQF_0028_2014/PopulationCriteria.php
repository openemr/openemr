<?php

/**
 * CQM NQF 0028(2014) Population Criteria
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
