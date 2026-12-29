<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteria;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaBuilder;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaDatabaseBucket;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaDatabaseCustom;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaLifestyle;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaType;

/**
 * @author aron
 */
class RuleCriteriaDatabaseBuilder extends RuleCriteriaBuilder
{
    public function __construct()
    {
    }

    /**
     * @return ?RuleCriteriaType
     */
    public function resolveRuleCriteriaType($method, $methodDetail, $value)
    {
        if (strpos((string) $method, "database")) {
            $exploded = explode("::", (string) $value);
            if ($exploded[0] == "LIFESTYLE") {
                return RuleCriteriaType::from(RuleCriteriaType::LIFESTYLE);
            }

            if ($exploded[0] == 'CUSTOM') {
                return RuleCriteriaType::from(RuleCriteriaType::CUSTOM_BUCKET);
            } else {
                return RuleCriteriaType::from(RuleCriteriaType::CUSTOM);
            }
        }

        return null;
    }

    /**
     * @param RuleCriteriaType $ruleCriteriaType
     */
    public function build($ruleCriteriaType, $value, $methodDetail): ?RuleCriteria
    {
        $exploded = explode("::", (string) $value);

        if ($ruleCriteriaType->code == RuleCriteriaType::LIFESTYLE) {
            $type = $exploded[1];
            return new RuleCriteriaLifestyle($type, count($exploded) > 2 ? $exploded[2] : null);
        }

        if ($ruleCriteriaType->code == RuleCriteriaType::CUSTOM_BUCKET) {
            $category = $exploded[1];
            $item = $exploded[2];
            $completed = $exploded[3] == "YES";
            $frequencyComparator = $exploded[4];
            $frequency = $exploded[5];
            return new RuleCriteriaDatabaseBucket(
                $category,
                $item,
                $completed,
                $frequencyComparator,
                $frequency
            );
        }

        if ($ruleCriteriaType->code == RuleCriteriaType::CUSTOM) {
            // Pad to exactly 6 segments so a malformed/short stored value
            // cannot blow up the typed RuleCriteriaDatabaseCustom constructor
            // with a null TypeError.
            $segments = array_pad(array_slice($exploded, 1, 6), 6, '');
            return new RuleCriteriaDatabaseCustom(...$segments);
        }

        return null;
    }

    /**
     *
     * @param RuleCriteriaType $ruleCriteriaType
     */
    public function newInstance($ruleCriteriaType): ?RuleCriteria
    {
        if ($ruleCriteriaType->code == RuleCriteriaType::LIFESTYLE) {
            return new RuleCriteriaLifestyle(null, null);
        }

        if ($ruleCriteriaType->code == RuleCriteriaType::CUSTOM_BUCKET) {
            return new RuleCriteriaDatabaseBucket("", "", true, "", "");
        }

        if ($ruleCriteriaType->code == RuleCriteriaType::CUSTOM) {
            $table = "";
            $column = "";
            $valueComparator = "";
            $value = "";
            $frequencyComparator = "";
            $frequency = "";
            return new RuleCriteriaDatabaseCustom("", "", "", "", "", "");
        }

        return null;
    }
}
