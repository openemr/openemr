<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class NQF_0028a extends AbstractCqmReport
{
    public function createPopulationCriteria(): CqmPopulationCrtiteriaFactory
    {
         return new NQF_0028a_PopulationCriteria();
    }
}
