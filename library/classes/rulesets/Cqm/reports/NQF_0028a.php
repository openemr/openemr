<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0028a extends AbstractCqmReport
{
    public function createPopulationCriteria(): CqmPopulationCrtiteriaFactory
    {
         return new Nqf0028aPopulationCriteria();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0028a::class, 'NQF_0028a');
