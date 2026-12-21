<?php

/**
 * Numeric range with exclusive bounds, used by the clinical rule types.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class Range
{
    const NEG_INF = -999999;
    const POS_INF = 999999;

    public function __construct(public $lowerBound, public $upperBound)
    {
    }

    public function test($val): bool
    {
        return $val > $this->lowerBound && $val < $this->upperBound;
    }
}
