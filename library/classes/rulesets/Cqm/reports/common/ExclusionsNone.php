<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class ExclusionsNone implements CqmFilterIF
{
    public function getTitle(): string
    {
        return "Exclusions: None";
    }

    public function test(CqmPatient $patient, $beginDate, $endDate): bool
    {
        return false;
    }
}
