<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Nqf0421 extends AbstractCqmReport
{
    public function createPopulationCriteria(): array
    {
        return [new Nqf0421PopulationCriteria1(), new Nqf0421PopulationCriteria2()];
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Nqf0421::class, 'NQF_0421');
