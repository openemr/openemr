<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteria;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaAge;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaBuilder;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaType;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\TimeUnit;

/**
 * @author aron
 */
class RuleCriteriaAgeBuilder extends RuleCriteriaBuilder
{
    /**
     * @return ?RuleCriteriaType
     */
    public function resolveRuleCriteriaType($method, $methodDetail, $value)
    {
        if (strpos((string) $method, "age_max")) {
            return RuleCriteriaType::from(RuleCriteriaType::AGE_MAX);
        }

        if (strpos((string) $method, "age_min")) {
            return RuleCriteriaType::from(RuleCriteriaType::AGE_MIN);
        }

        return null;
    }

    /**
     * @param RuleCriteriaType $ruleCriteriaType
     */
    public function build($ruleCriteriaType, $value, $methodDetail): RuleCriteria
    {
        $method = $ruleCriteriaType->method;
        $criteria = new RuleCriteriaAge(
            $method == 'age_max' ? 'max' : 'min',
            $value,
            TimeUnit::from($methodDetail)
        );

        $criteria->value = $value;
        return $criteria;
    }

    /**
     *
     * @param RuleCriteriaType $criteriaType
     */
    public function newInstance($criteriaType): ?RuleCriteria
    {
        if ($criteriaType->code == RuleCriteriaType::AGE_MIN) {
            return new RuleCriteriaAge('min');
        }

        if ($criteriaType->code == RuleCriteriaType::AGE_MAX) {
            return new RuleCriteriaAge('max');
        }

        return null;
    }
}
