<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0024PopulationCriteria3 implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria 3";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new Nqf0024InitialPatientPopulation3();
    }

    public function createNumerators(): array
    {
        return [new Nqf0024Numerator1(), new Nqf0024Numerator2(), new Nqf0024Numerator3()];
    }

    public function createDenominator(): CqmFilterIF
    {
        return new Nqf0024Denominator();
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
class_alias(Nqf0024PopulationCriteria3::class, 'NQF_0024_PopulationCriteria3');
