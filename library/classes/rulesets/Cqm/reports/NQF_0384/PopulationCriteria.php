<?php

/**
 * CQM NQF 0384 Population Criteria
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class NQF_0384_PopulationCriteria implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new NQF_0384_InitialPatientPopulation();
    }

    public function createNumerators(): CqmFilterIF
    {
        return new NQF_0384_Numerator();
    }

    public function createDenominator(): CqmFilterIF
    {
        return new NQF_0384_Denominator();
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
