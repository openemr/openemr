<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0064PopulationCriteria implements CqmPopulationCrtiteriaFactory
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
        return [new Nqf0064Numerator1(), new Nqf0064Numerator2()];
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

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0064PopulationCriteria::class, 'NQF_0064_PopulationCriteria');
