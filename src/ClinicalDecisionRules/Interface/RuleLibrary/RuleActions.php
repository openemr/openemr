<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleAction;

/**
 * @author aron
 */
class RuleActions
{
    public $actions = [];

    public function __construct()
    {
    }

    /**
     * @param RuleAction $action
     */
    public function add($action)
    {
        array_push($this->actions, $action);
    }
}
