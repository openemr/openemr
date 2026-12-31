<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0421PopulationCriteria1 implements CqmPopulationCrtiteriaFactory
{
    public function getTitle(): string
    {
        return "Population Criteria 1";
    }

    public function createInitialPatientPopulation(): CqmFilterIF
    {
        return new Nqf0421InitialPatientPopulation();
    }

    public function createNumerators(): CqmFilterIF
    {
        return new Nqf0421Numerator1();
    }

    public function createDenominator(): CqmFilterIF
    {
        return new Nqf0421Denominator();
    }

    public function createExclusion(): CqmFilterIF
    {
        return new Nqf0421Exclusion();
    }

    public function createDenominatorException(): CqmFilterIF
    {
        return new ExceptionsNone();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0421PopulationCriteria1::class, 'NQF_0421_PopulationCriteria1');
