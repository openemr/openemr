<?php

/**
 * Clinical decision rule target and action group
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleActions;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleTargets;

/**
 * Description of RuleGroup
 *
 * @author ken
 */
class RuleTargetActionGroup
{
    /**
     * @var RuleActions
     */
    public $ruleTargets;

    /**
     * @var RuleTargets
     */
    public $ruleActions;

    public function __construct(public $groupId = null)
    {
        $this->ruleActions = new RuleActions();
        $this->ruleTargets = new RuleTargets();
    }

    public function setRuleTargets(RuleTargets $ruleTargets)
    {
        $this->ruleTargets = $ruleTargets;
    }

    public function setRuleActions(RuleActions $ruleActions)
    {
        $this->ruleActions = $ruleActions;
    }

    public function updateFromRequest()
    {
    }
}
