<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\Common;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\CodeManager;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteria;

/**
 * @author aron
 */
class RuleCriteriaDiagnosis extends RuleCriteria
{
    public function __construct(public $title, public $codeType = '', public $id = '')
    {
    }

    public function getRequirements(): string
    {
        $codeManager = new CodeManager();
        $code = $codeManager->get($this->id);
        if (is_null($code)) {
            return $this->codeType . ":" . $this->id;
        }

        return $code->display();
    }

    public function getTitle()
    {
        return $this->title;
    }

    public function getView(): string
    {
        return "diagnosis.php";
    }

    public function getDbView()
    {
        $dbView = parent::getDbView();

        $dbView->method = "lists";
        $dbView->methodDetail = "medical_problem";
        $dbView->value = $this->codeType . "::" . $this->id;
        return $dbView;
    }

    public function updateFromRequest()
    {
        parent::updateFromRequest();
        $value = Common::post("fld_value");
        $exploded = explode(" ", $value);
        $diagInfo = explode(":", $exploded[0]);
        $this->codeType = $diagInfo[0];
        $this->id = $diagInfo[1];
    }
}
