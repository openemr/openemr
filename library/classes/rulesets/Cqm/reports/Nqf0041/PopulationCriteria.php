<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0041PopulationCriteria implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new Nqf0041InitialPatientPopulation();
    }

    public function createNumerators(): CqmFilterIF
    {
        return new Nqf0041Numerator();
    }

    public function createDenominator(): CqmFilterIF
    {
        return new Nqf0041Denominator();
    }

    public function createExclusion(): CqmFilterIF
    {
        return new Nqf0041Exclusions();
    }

    public function createDenominatorException(): CqmFilterIF
    {
        return new ExceptionsNone();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0041PopulationCriteria::class, 'NQF_0041_PopulationCriteria');
