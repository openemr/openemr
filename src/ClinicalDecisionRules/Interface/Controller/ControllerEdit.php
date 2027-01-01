<?php

namespace OpenEMR\ClinicalDecisionRules\Interface\Controller;

use OpenEMR\ClinicalDecisionRules\Interface\BaseController;
use OpenEMR\ClinicalDecisionRules\Interface\Common;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervalDetail;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervalRange;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervals;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervalType;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleAction;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\RuleCriteriaType;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\TimeUnit;
use OpenEMR\Common\Http\QueryString;

/**
 * interface/super/rules/controllers/edit/controller.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
class ControllerEdit extends BaseController
{
    public function __construct()
    {
        parent::__construct();
    }

    public function actionSummary()
    {
        $ruleId = Common::get('id');
        $rule = $this->getRuleManager()->getRule($ruleId);
        $rule ??= $this->getRuleManager()->newRule();

        $this->viewBean->rule = $rule;
        $this->set_view("summary.php");
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionSummary(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_summary() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionSummary();
    }

    public function actionSubmitSummary()
    {
        $ruleId = Common::post('id');
        $values = [
            'title'
            ,'developer'
            ,'funding_source'
            ,'release'
            ,'web_reference'
            ,'bibliographic_citation'
            ,'linked_referential_cds'
            ,'patient_dob_usage'
            ,'patient_ethnicity_usage'
            ,'patient_health_status_usage'
            ,'patient_gender_identity_usage'
            ,'patient_language_usage'
            ,'patient_race_usage'
            ,'patient_sex_usage'
            ,'patient_sexual_orientation_usage'
            ,'patient_sodh_usage'
        ];
        $rule = $this->getRuleManager()->getRule($ruleId);
        $rule ??= $this->getRuleManager()->newRule();
            $ruleTypes = Common::post('fld_ruleTypes') ?? [];
        if (!is_array($ruleTypes)) {
            $ruleTypes = [$ruleTypes];
        }
        // ruleTypes is an array of string values
        $rule->ruleTypes = $ruleTypes;

            // TODO: could write a validator here
        foreach ($values as $val) {
            if (property_exists($rule, $val)) {
                $rule->{$val} = Common::post('fld_' . $val, '');
            }
        }
        // its a new rule submit
        $ruleId = $this->getRuleManager()->updateSummaryForRule($rule);
        // redirect to the intervals page
        $this->redirect('index.php?' . QueryString::buildUntyped(['action' => 'edit!intervals', 'id' => $ruleId]));
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionSubmitSummary(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_submit_summary() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionSubmitSummary();
    }

    public function actionIntervals()
    {
        $ruleId = Common::get('id');
        $rule = $this->getRuleManager()->getRule($ruleId);

        $this->viewBean->rule = $rule;
        $this->set_view("intervals.php");
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionIntervals(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_intervals() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionIntervals();
    }

    public function actionSubmitIntervals()
    {
        // parse results from response
        $ruleId = Common::post('id');
        $rule = $this->getRuleManager()->getRule($ruleId);

        // new intervals object
        $intervals = new ReminderIntervals();
        $change = false;
        foreach (ReminderIntervalType::values() as $type) {
            foreach (ReminderIntervalRange::values() as $range) {
                $amtKey = $type->code . "-" . $range->code;
                $timeKey = $amtKey . "-timeunit";

                $amt = Common::post($amtKey);
                $timeUnit = TimeUnit::from(Common::post($timeKey));

                if ($amt && $timeUnit) {
                    $detail = new ReminderIntervalDetail($type, $range, $amt, $timeUnit);
                    $intervals->addDetail($detail);
                    $change = true;
                }
            }
        }

        if ($change) {
            $this->getRuleManager()->updateIntervals($rule, $intervals);
        }

        $this->redirect('index.php?' . QueryString::buildUntyped(['action' => 'detail!view', 'id' => $ruleId]));
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionSubmitIntervals(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_submit_intervals() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionSubmitIntervals();
    }

    public function actionFilter()
    {
        $ruleId = Common::get('id');
        $rule = $this->getRuleManager()->getRule($ruleId);
        $guid = Common::get('guid');
        $criteria = $this->getRuleManager()->getRuleFilterCriteria($rule, $guid);

        $this->viewBean->type = "filter";
        $this->viewBean->rule = $rule;
        $this->viewBean->criteria = $criteria;

        $this->addHelper("common.php");

        $this->set_view($criteria->getView(), "criteria.php");
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionFilter(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_filter() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionFilter();
    }

    public function actionDeleteFilter()
    {
        $ruleId = Common::get('id');
        $rule = $this->getRuleManager()->getRule($ruleId);
        $guid = Common::get('guid');
        $this->getRuleManager()->deleteRuleFilter($rule, $guid);
        $this->redirect('index.php?' . QueryString::build(['action' => 'detail!view', 'id' => $ruleId]));
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionDeleteFilter(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_delete_filter() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionDeleteFilter();
    }

    public function actionTarget()
    {
        $ruleId = Common::get('id');
        $rule = $this->getRuleManager()->getRule($ruleId);
        $guid = Common::get('guid');
        $criteria = $this->getRuleManager()->getRuleTargetCriteria($rule, $guid);

        $this->viewBean->type = "target";
        $this->viewBean->rule = $rule;
        $this->viewBean->criteria = $criteria;

        $this->addHelper("common.php");

        $this->set_view($criteria->getView(), "criteria.php");
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionTarget(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_target() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionTarget();
    }

    public function actionDeleteTarget()
    {
        $ruleId = Common::get('id');
        $rule = $this->getRuleManager()->getRule($ruleId);
        $guid = Common::get('guid');
        $this->getRuleManager()->deleteRuleTarget($rule, $guid);
        $this->redirect('index.php?' . QueryString::build(['action' => 'detail!view', 'id' => $ruleId]));
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionDeleteTarget(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_delete_target() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionDeleteTarget();
    }

    public function actionCodes()
    {
        $search = Common::get('q');
        $codes = $this->getCodeManager()->search($search);
        foreach ($codes as $code) {
            echo text($code->display()) . "|" . text($code->id) . "\n";
        }
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionCodes(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_codes() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionCodes();
    }

    public function actionCategories()
    {
        $stmts = sqlStatement("SELECT option_id, title FROM list_options WHERE list_id = 'rule_action_category' AND activity = 1");
        for ($iter = 0; $row = sqlFetchArray($stmts); $iter++) {
            $columns[] = ["code" => $row['option_id'], "lbl" => xl_list_label($row['title'])];
        }

        $this->emit_json($columns);
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionCategories(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_categories() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionCategories();
    }

    public function actionItems()
    {
        $stmts = sqlStatement("SELECT option_id, title FROM list_options WHERE list_id = 'rule_action' AND activity = 1");
        for ($iter = 0; $row = sqlFetchArray($stmts); $iter++) {
            $columns[] = ["code" => $row['option_id'], "lbl" => xl_list_label($row['title'])];
        }

        $this->emit_json($columns);
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionItems(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_items() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionItems();
    }

    public function actionColumns()
    {
        $columns = [];
        $table = Common::get('table');
        $stmts = sqlStatement("SHOW COLUMNS FROM " . escape_table_name($table));
        for ($iter = 0; $row = sqlFetchArray($stmts); $iter++) {
            $columns[] = $row['Field'];
        }

        $this->emit_json($columns);
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionColumns(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_columns() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionColumns();
    }

    public function actionSubmitCriteria()
    {
        // parse results from response
        $ruleId = Common::post('id');
        $groupId = Common::post('group_id');
        $rule = $this->getRuleManager()->getRule($ruleId);

        $guid = Common::post('guid');
        $type = Common::post('type');
        if ($type == "filter") {
            $criteria = $this->getRuleManager()->getRuleFilterCriteria($rule, $guid);
        } else {
            $criteria = $this->getRuleManager()->getRuleTargetCriteria($rule, $guid);
        }

        if (is_null($criteria)) {
            $criteriaType = RuleCriteriaType::from(Common::post('criteriaTypeCode'));
            $criteria = $this->getRuleManager()->createFilterRuleCriteria($rule, $criteriaType);
        }

        if (!is_null($criteria)) {
            $dbView = $criteria->getDbView();
            $criteria->updateFromRequest();
            $dbView = $criteria->getDbView();

            if ($type == "filter") {
                $this->ruleManager->updateFilterCriteria($rule, $criteria);
            } else {
                $this->ruleManager->updateTargetCriteria($rule, $criteria);
            }
        }

        $this->redirect('index.php?' . QueryString::buildUntyped(['action' => 'detail!view', 'id' => $ruleId]));
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionSubmitCriteria(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_submit_criteria() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionSubmitCriteria();
    }

    public function actionAction()
    {
        $ruleId = Common::get('id');
        $rule = $this->getRuleManager()->getRule($ruleId);
        $guid = Common::get('guid');
        $action = $this->getRuleManager()->getRuleAction($rule, $guid);
        $this->viewBean->action = $action;
        $this->viewBean->rule = $rule;
        $this->addHelper("common.php");
        $this->set_view("action.php");
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionAction(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_action() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionAction();
    }

    public function actionDeleteAction()
    {
        $ruleId = Common::get('id');
        $rule = $this->getRuleManager()->getRule($ruleId);
        $guid = Common::get('guid');
        $action = $this->getRuleManager()->deleteRuleAction($rule, $guid);
        $this->redirect('index.php?' . QueryString::build(['action' => 'detail!view', 'id' => $ruleId]));
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionDeleteAction(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_delete_action() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionDeleteAction();
    }

    public function actionAddAction()
    {
        $ruleId = Common::get('id');
        $groupId = Common::get('group_id');
        $rule = $this->getRuleManager()->getRule($ruleId);
        $action = new RuleAction();
        $action->id = $ruleId;
        $action->groupId = $groupId;
        $this->viewBean->action = $action;
        $this->viewBean->rule = $rule;
        $this->addHelper("common.php");
        $this->set_view("action.php");
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionAddAction(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_add_action() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionAddAction();
    }

    public function actionSubmitAction()
    {
        $ruleId = Common::post('id');
        $rule = $this->getRuleManager()->getRule($ruleId);
        $groupId = Common::post('group_id');
        $guid = Common::post('guid');

        $category = Common::post("fld_category");
        $categoryLbl = Common::post("fld_category_lbl");
        $item = Common::post("fld_item");
        $itemLbl = Common::post("fld_item_lbl");
        $link = Common::post("fld_link");
        $message = Common::post("fld_message");
        $fld_target_guid = Common::post("fld_target");
        $customOption = Common::post("fld_custom_input") == "yes" ? 1 : 0;

        $action = $this->getRuleManager()->getRuleAction($rule, $guid);
        if (is_null($action)) {
            $action = new RuleAction();
            $action->id = $ruleId;
        }

        // update from post
        $action->category = $category;
        $action->categoryLbl = $categoryLbl;
        $action->item = $item;
        $action->itemLbl = $itemLbl;
        $action->groupId = $groupId;
        $action->customRulesInput = $customOption;
        $action->reminderLink = $link;
        $action->reminderMessage = $message;
        $action->targetCriteria = $fld_target_criteria ?? null;

        $this->getRuleManager()->updateRuleAction($action);
        $this->redirect('index.php?' . QueryString::buildUntyped(['action' => 'detail!view', 'id' => $ruleId]));
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionSubmitAction(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_submit_action() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionSubmitAction();
    }

    public function actionAddCriteria()
    {
        $type = Common::get("criteriaType");
        $id = Common::get("id");
        $groupId = Common::get("group_id");

        if ($type === "filter") {
            $allowed = $this->getRuleManager()->getAllowedFilterCriteriaTypes();
        }

        if ($type === "target") {
            $allowed = $this->getRuleManager()->getAllowedTargetCriteriaTypes();
        }

        $this->viewBean->allowed = $allowed;
        $this->viewBean->id = $id;
        $this->viewBean->groupId = $groupId;
        $this->viewBean->type = $type;
        $this->addHelper("common.php");
        $this->set_view("add_criteria.php");
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionAddCriteria(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_add_criteria() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionAddCriteria();
    }

    public function actionChooseCriteria()
    {
        $type = Common::get("type");
        $id = Common::get("id");
        $groupId = Common::get("group_id");

        $criteriaType = RuleCriteriaType::from(Common::get("criteriaType"));
        $rule = $this->getRuleManager()->getRule($id);

        if ($type === "filter") {
            $criteria = $this->getRuleManager()->createFilterRuleCriteria($rule, $criteriaType);
        }

        if ($type === "target") {
            $criteria = $this->getRuleManager()->createTargetRuleCriteria($rule, $criteriaType);
        }

        $criteria->groupId = $groupId;
        $this->viewBean->type = $type;
        $this->viewBean->rule = $rule;
        $this->viewBean->criteria = $criteria;

        $this->addHelper("common.php");

        $this->set_view($criteria->getView(), "criteria.php");
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionChooseCriteria(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_choose_criteria() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionChooseCriteria();
    }
}
