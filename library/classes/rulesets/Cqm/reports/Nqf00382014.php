<?php

/**
 * CQM NQF 0038(2014)
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class Nqf00382014 extends AbstractCqmReport
{
    public function createPopulationCriteria(): CqmPopulationCrtiteriaFactory
    {
         return new Nqf00382014PopulationCriteria();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf00382014::class, 'NQF_0038_2014');
