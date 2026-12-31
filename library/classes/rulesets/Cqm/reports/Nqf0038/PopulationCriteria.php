<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0038PopulationCriteria implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new Nqf0038InitialPatientPopulation();
    }

    public function createNumerators(): array
    {
        return [
            new Nqf0038Numerator1(),
            new Nqf0038Numerator2(),
            new Nqf0038Numerator3(),
            new Nqf0038Numerator4(),
            new Nqf0038Numerator5(),
            new Nqf0038Numerator6(),
            new Nqf0038Numerator7(),
            new Nqf0038Numerator8(),
            new Nqf0038Numerator9(),
            new Nqf0038Numerator10(),
            new Nqf0038Numerator11(),
            new Nqf0038Numerator12(),
        ];
    }

    public function createDenominator(): CqmFilterIF
    {
        return new Nqf0038Denominator();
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
class_alias(Nqf0038PopulationCriteria::class, 'NQF_0038_PopulationCriteria');
