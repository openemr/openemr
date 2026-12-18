<?php

/**
 * Database view of clinical decision rule criteria
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

/**
 * Description of RuleCriteriaDbModel
 *
 * @author aron
 */
class RuleCriteriaDbView
{
    public $method;
    public $methodDetail;
    public $optional;
    public $inclusion;

    public $interval;
    public $intervalType;

    public $value;

    public function __construct()
    {
    }

    public function set($i)
    {
        $this->intervalType = $i;
    }

    public function get()
    {
        return $this->intervalType;
    }
}
