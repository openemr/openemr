<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteria;

/**
 * @author aron
 */
class RuleFilters
{
    public $ruleId;
    public $criteria = [];

    public function __construct()
    {
    }

    /**
     * @param RuleCriteria $criteria
     */
    public function add($criteria)
    {
        array_push($this->criteria, $criteria);
    }
}
