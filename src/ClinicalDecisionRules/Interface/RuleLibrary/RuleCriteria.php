<?php

/**
 * Base class for clinical decision rule criteria
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\Common;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaDbView;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaType;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\TimeUnit;
use OpenEMR\ClinicalDecisionRules\Interface\RuleTemplateExtension;

/**
 * Description of OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteria
 *
 * @author aron
 */
abstract class RuleCriteria
{
    /**
     * if true, then criteria is optional; required otherwise
     *
     * @var bool
     */
    public $optional;

    /**
     * if true, then criteira is an inclusion; exclusion otherwise
     *
     * @var bool
     */
    public $inclusion = true;

    /**
     * @var string
     */
    public $interval;

    /**
     * @var TimeUnit
     */
    public $intervalType;

    /**
     * uniquely identifies this criteria
     *
     * @var string
     */
    public $guid;

    /**
     *
     * @var RuleCriteriaType
     */
    public $criteriaType;

    public $groupId;

    public function getCharacteristics()
    {
        // HR: reverse this to match logic behavior
        $characteristics = $this->optional ? xl("Required") : xl("Optional");
        $characteristics .= " ";
        $characteristics .= $this->inclusion ? xl("Inclusion") : xl("Exclusion");

        return $characteristics;
    }

    abstract public function getRequirements();

    abstract public function getTitle();

    abstract public function getView();

    public function getInterval()
    {
        if (is_null($this->interval) || is_null($this->intervalType)) {
            return null;
        }

        return $this->interval . " x " . $this->intervalType->lbl;
    }

    protected function getLabel($value, $list_id)
    {
        return RuleTemplateExtension::getLabel($value, $list_id);
    }

    protected function getLayoutLabel($value, $form_id)
    {
        return RuleTemplateExtension::getLayoutLabel($value, $form_id);
    }

    protected function decodeComparator($comparator)
    {
        return match ($comparator) {
            "eq" => "",
            "ne" => "!=",
            "gt" => ">",
            "lt" => "<",
            "ge" => ">=",
            "le" => "<=",
            default => "",
        };
    }

    /**
     * @return RuleCriteriaDbView
     */
    public function getDbView()
    {
        $dbView = new RuleCriteriaDbView();
        $dbView->inclusion = $this->inclusion;
        $dbView->optional = $this->optional;
        $dbView->interval = $this->interval;
        $dbView->intervalType = $this->intervalType->code ?? null;

        return $dbView;
    }

    public function updateFromRequest()
    {
        $inclusion = "yes" === Common::postString("fld_inclusion");
        $optional = "yes" === Common::postString("fld_optional");
        $groupId = Common::postString("group_id");
        $interval = Common::postString("fld_target_interval");
        $intervalType = TimeUnit::from(Common::postString("fld_target_interval_type"));

        $this->groupId = $groupId;
        $this->optional = $optional;
        $this->inclusion = $inclusion;
        $this->interval = $interval;
        $this->intervalType = $intervalType;
    }
}
