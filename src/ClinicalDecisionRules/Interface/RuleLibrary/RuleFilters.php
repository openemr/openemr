<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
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
    /** @var list<RuleCriteria> */
    public $criteria = [];

    public function __construct()
    {
    }

    /**
     * @param RuleCriteria $criteria
     */
    public function add($criteria)
    {
        $this->criteria[] = $criteria;
    }
}
