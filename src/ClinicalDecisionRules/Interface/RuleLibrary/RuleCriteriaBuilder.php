<?php

/**
 * Base builder for clinical decision rule criteria
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteria;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaType;

/**
 * Description of OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaBuilder
 *
 * @author aron
 */
abstract class RuleCriteriaBuilder
{
    /**
     * @return ?RuleCriteriaType
     */
    abstract public function resolveRuleCriteriaType($method, $methodDetail, $value);

    /**
     * @param RuleCriteriaType $ruleCriteriaType
     */
    abstract public function build($ruleCriteriaType, $value, $methodDetail): ?RuleCriteria;

    abstract public function newInstance($criteriaType): ?RuleCriteria;
}
