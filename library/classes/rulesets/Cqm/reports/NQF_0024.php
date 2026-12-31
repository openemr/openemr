<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class NQF_0024 extends AbstractCqmReport
{
    public function createPopulationCriteria(): array
    {
        return [
            new NQF_0024_PopulationCriteria1(),
            new NQF_0024_PopulationCriteria2(),
            new NQF_0024_PopulationCriteria3(),
        ];
    }
}
