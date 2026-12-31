<?php

/**
 * CQM NQF 0038(2014) Population Criteria
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf00382014PopulationCriteria implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new Nqf00382014InitialPatientPopulation();
    }

    public function createNumerators(): CqmFilterIF
    {
        return new Nqf00382014Numerator();
    }

    public function createDenominator(): CqmFilterIF
    {
        return new Nqf00382014Denominator();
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

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf00382014PopulationCriteria::class, 'NQF_0038_2014_PopulationCriteria');
