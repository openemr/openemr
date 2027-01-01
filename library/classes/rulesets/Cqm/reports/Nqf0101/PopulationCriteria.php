<?php

/**
 * CQM NQF 0101 Population Criteria
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0101PopulationCriteria implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new Nqf0101InitialPatientPopulation();
    }

    public function createNumerators(): CqmFilterIF
    {
        return new Nqf0101Numerator();
    }

    public function createDenominator(): CqmFilterIF
    {
        return new Nqf0101Denominator();
    }

    public function createExclusion(): CqmFilterIF
    {
        return new ExclusionsNone();
    }

    public function createDenominatorException(): CqmFilterIF
    {
        return new Nqf0101DenominatorException();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0101PopulationCriteria::class, 'NQF_0101_PopulationCriteria');
