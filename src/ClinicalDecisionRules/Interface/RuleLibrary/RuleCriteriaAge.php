<?php

/**
 * Clinical decision rule age criteria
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
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteria;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\TimeUnit;

/**
 * Description of OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaAge
 *
 * @author aron
 */
class RuleCriteriaAge extends RuleCriteria
{
    /**
     *
     * @param TimeUnit $timeUnit
     */
    public function __construct(public $type, public $value = null, public $timeUnit = null)
    {
    }

    public function getRequirements()
    {
        return $this->value;
    }

    public function getTitle(): string
    {
        $title = xl("Age");
        if ($this->type == "min") {
            $title .= " " . xl("Min");
        } else {
            $title .= " " . xl("Max");
        }

        $title .= " (" . $this->timeUnit->lbl . ")";
        return $title;
    }

    public function getType(): string
    {
        if ($this->type == "min") {
            return xl("Min");
        } else {
            return xl("Max");
        }
    }

    public function getView(): string
    {
        return "age.php";
    }

    public function getDbView()
    {
        $dbView = parent::getDbView();

        $dbView->method = "age_" . $this->type;
        $dbView->methodDetail = $this->timeUnit->code ?? null;
        $dbView->value = $this->value ?? null;
        return $dbView;
    }

    public function updateFromRequest()
    {
        parent::updateFromRequest();
        $age = Common::post("fld_value");
        $timeUnit = TimeUnit::from(Common::post("fld_timeunit"));
        if ($timeUnit == null) {
            $timeUnit = TimeUnit::from(Common::post("fld_target_interval_type"));
        }

        $this->value = $age;
        $this->timeUnit = $timeUnit;
    }
}
