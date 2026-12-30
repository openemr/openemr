<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

interface CqmPopulationCrtiteriaFactory extends RsFilterIF
{
    public function createInitialPatientPopulation(): CqmFilterIF;
    public function createDenominator(): CqmFilterIF;
    public function createNumerators();
    public function createExclusion(): CqmFilterIF;
    public function createDenominatorException(): CqmFilterIF;
}
