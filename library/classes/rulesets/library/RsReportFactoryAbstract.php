<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

abstract class RsReportFactoryAbstract
{
    abstract public function createReport($className, $rowRule, $patients, $dateTarget, $options);
}
