<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteria;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaAgeBuilder;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaDatabaseBuilder;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaListsBuilder;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaSexBuilder;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaType;

/**
 * @author aron
 */
abstract class RuleCriteriaFactory
{
    public $strategyMap;

    public function __construct()
    {
        $this->strategyMap[RuleCriteriaType::AGE_MIN] = new RuleCriteriaAgeBuilder();
        $this->strategyMap[RuleCriteriaType::AGE_MAX] = new RuleCriteriaAgeBuilder();
        $this->strategyMap[RuleCriteriaType::SEX] = new RuleCriteriaSexBuilder();

        $this->strategyMap[RuleCriteriaType::ISSUE] = new RuleCriteriaListsBuilder();
        $this->strategyMap[RuleCriteriaType::MEDICATION] = new RuleCriteriaListsBuilder();
        $this->strategyMap[RuleCriteriaType::DIAGNOSIS] = new RuleCriteriaListsBuilder();
        $this->strategyMap[RuleCriteriaType::SURGERY] = new RuleCriteriaListsBuilder();
        $this->strategyMap[RuleCriteriaType::ALLERGY] = new RuleCriteriaListsBuilder();

        $this->strategyMap[RuleCriteriaType::LIFESTYLE] = new RuleCriteriaDatabaseBuilder();
        $this->strategyMap[RuleCriteriaType::CUSTOM] = new RuleCriteriaDatabaseBuilder();
        $this->strategyMap[RuleCriteriaType::CUSTOM_BUCKET] = new RuleCriteriaDatabaseBuilder();
    }

    public function resolveCriteriaType($method, $methodDetail, $ruleValue)
    {
        $strategyMap = $this->getStrategyMap();
        $criteriaType = null;
        foreach ($strategyMap as $value) {
            $criteriaType = $value->resolveRuleCriteriaType($method, $methodDetail, $ruleValue);
            if ($criteriaType != null) {
                return $criteriaType;
            }
        }

        return $criteriaType;
    }

    /**
     *
     * @param RuleCriteria $criteria
     */
    public function build(
        $ruleId,
        $guid,
        $inclusion,
        $optional,
        $method,
        $methodDetail,
        $value
    ) {

        $criteriaType = $this->resolveCriteriaType($method, $methodDetail, $value);
        if ($criteriaType == null) {
            // could not resolve a criteria
            return null;
        }

        $builder = $this->getBuilderFor($criteriaType);
        if (is_null($builder)) {
            // if no builder, then its an unrecognized criteria
            return null;
        }

        $criteria = $builder->build($criteriaType, $value, $methodDetail);
        if (is_null($criteria)) {
            return null;
        }

        $criteria->inclusion = $inclusion;
        $criteria->optional = $optional;
        $criteria->guid = $guid;
        $criteria->criteriaType = $criteriaType;
        $this->modify($criteria, $ruleId);

        return $criteria;
    }

    /**
     *
     * @param string $ruleId
     * @param RuleCriteriaType $criteriaType
     */
    public function buildNewInstance($ruleId, $criteriaType)
    {
        $strategyMap = $this->getStrategyMap();
        $builder = $this->getBuilderFor($criteriaType);
        if (is_null($builder)) {
            // if no builder, then its an unrecognized criteria
            return null;
        }

        $criteria = $builder->newInstance($criteriaType);
        if (is_null($criteria)) {
            return null;
        }

        $criteria->criteriaType = $criteriaType;

        return $criteria;
    }

    public function getStrategyMap()
    {
        return $this->strategyMap;
    }

    /**
     *
     * @param RuleCriteriaType $criteriaType
     * @return ?RuleCriteriaBuilder
     */
    public function getBuilderFor($criteriaType)
    {
        $map = $this->getStrategyMap();
        return $map[$criteriaType->code];
    }

    abstract public function modify($criteria, $ruleId);
}
