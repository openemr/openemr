<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class NQF_0421 extends AbstractCqmReport
{
    public function createPopulationCriteria(): array
    {
         $populationCriteria = [];
         $populationCriteria[] = new NQF_0421_PopulationCriteria1();
         $populationCriteria[] = new NQF_0421_PopulationCriteria2();
         return $populationCriteria;
    }
}
