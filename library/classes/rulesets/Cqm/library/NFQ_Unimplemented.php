<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once('AbstractCqmReport.php');

class NqfUnimplemented extends AbstractCqmReport implements RsUnimplementedIF
{
    public function __construct()
    {
        parent::__construct([], [], null);
    }

    public function createPopulationCriteria(): null
    {
         return null;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(NqfUnimplemented::class, 'NQF_Unimplemented');
