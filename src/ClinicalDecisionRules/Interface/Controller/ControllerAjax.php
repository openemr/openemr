<?php

/**
 * database interaction for admin-gui rules plan mappings.
 *
 * Functions to allow safe database modifications
 * during changes to rules-plan mapping in Admin UI.
 *
 * @package   OpenEMR
 * @author    Jan Jajalla <jajalla23@gmail.com>
 * @author    Roberto Vasquez <roberto.gagliotta@gmail.com>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2014 Jan Jajalla <Jajalla23@gmail.com>
 * @copyright Copyright (c) 2014 Roberto Vasquez <robertogagliotta@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\Controller;

use OpenEMR\ClinicalDecisionRules\Interface\BaseController;
use OpenEMR\ClinicalDecisionRules\Interface\Common;
use OpenEMR\ClinicalDecisionRules\Interface\RulesPlanMappingEventHandlers;

class ControllerAjax extends BaseController
{
    public function actionGetNonCQMPlans()
    {
        $plans = RulesPlanMappingEventHandlers::getNonCQMPlans();
        $this->emit_json($plans);
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionGetNonCQMPlans(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_getNonCQMPlans() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionGetNonCQMPlans();
    }

    public function actionGetRulesOfPlan()
    {
        $rules = RulesPlanMappingEventHandlers::getRulesInPlan(Common::get('plan_id'));
        $rules_list = [];

        foreach ($rules as $key => $value) {
            $rule_info = ['rule_id' => $key, 'rule_title' => $value];
            $rules_list[] = $rule_info;
        }

        $this->emit_json($rules_list);
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionGetRulesOfPlan(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_getRulesOfPlan() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionGetRulesOfPlan();
    }

    public function actionGetRulesNotInPlan()
    {
        $rules = RulesPlanMappingEventHandlers::getRulesNotInPlan(Common::get('plan_id'));
        $rules_list = [];

        foreach ($rules as $key => $value) {
            $rule_info = ['rule_id' => $key, 'rule_title' => $value];
            $rules_list[] = $rule_info;
        }

        $this->emit_json($rules_list);
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionGetRulesNotInPlan(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_getRulesNotInPlan() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionGetRulesNotInPlan();
    }

    public function actionGetRulesInAndNotInPlan()
    {
        $plan_id = Common::get('plan_id');
        $rules = RulesPlanMappingEventHandlers::getRulesInPlan($plan_id);
        $rules_list = [];

        foreach ($rules as $key => $value) {
            $rule_info = ['rule_id' => $key, 'rule_title' => $value, 'selected' => 'true'];
            $rules_list[] = $rule_info;
        }

        $rules = RulesPlanMappingEventHandlers::getRulesNotInPlan($plan_id);
        foreach ($rules as $key => $value) {
            $rule_info = ['rule_id' => $key, 'rule_title' => $value, 'selected' => 'false'];
            $rules_list[] = $rule_info;
        }

        $this->emit_json($rules_list);
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionGetRulesInAndNotInPlan(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_getRulesInAndNotInPlan() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionGetRulesInAndNotInPlan();
    }

    public function actionCommitChanges()
    {
        $data = json_decode(file_get_contents('php://input'), true);

        $plan_id = $data['plan_id'];
        $added_rules = $data['added_rules'];
        $removed_rules = $data['removed_rules'];
        $plan_name = $data['plan_name'];

        if ($plan_id == 'add_new_plan') {
            try {
                $plan_id = RulesPlanMappingEventHandlers::addNewPlan($plan_name, $added_rules);
            } catch (\Throwable $e) {
                $status_code = '001';
                $status_mssg = $e->getMessage();

                if ($e->getMessage() == "002") {
                    $status_code = '002';
                    $status_mssg = xl('Plan Name Already Exists');
                } elseif ($e->getMessage() == "003") {
                    $status_code = '003';
                    $status_mssg = xl('Plan Already in list_options');
                }

                $status = ['status_code' => $status_code, 'status_message' => $status_mssg, 'plan_id' => $plan_id, 'plan_title' => $plan_name];
                $this->emit_json($status);

                return;
            }
        } elseif (!empty($plan_id)) {
            RulesPlanMappingEventHandlers::submitChanges($plan_id, $added_rules, $removed_rules);
        }

        $status = ['status_code' => '000', 'status_message' => 'Success', 'plan_id' => $plan_id, 'plan_title' => $plan_name];
        $this->emit_json($status);
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionCommitChanges(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_commitChanges() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionCommitChanges();
    }

    public function actionDeletePlan()
    {
        $plan_id = Common::get('plan_id');
        RulesPlanMappingEventHandlers::deletePlan($plan_id);
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionDeletePlan(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_deletePlan() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionDeletePlan();
    }

    public function actionTogglePlanStatus()
    {
        $dataToggle = json_decode(file_get_contents('php://input'), true);
        $plan_id_toggle = $dataToggle['selected_plan'];
        $active_inactive = $dataToggle['plan_status'];
        $nm_flag = ($active_inactive !== 'deactivate');

        try {
            RulesPlanMappingEventHandlers::togglePlanStatus($plan_id_toggle, $nm_flag);
        } catch (\Throwable $e) {
            // do a preg replace of all non-numeric values in exception message to just be safe in our values here
            $code_back = $e->getMessage();
            $code_back = preg_replace('/[^0-9]/', '', $code_back);
            $this->emit_json($code_back);
        }
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionTogglePlanStatus(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_togglePlanStatus() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionTogglePlanStatus();
    }

    public function actionGetPlanStatus()
    {
        $plan_id = Common::get('plan_id');
        $isPlanActive = RulesPlanMappingEventHandlers::isPlanActive($plan_id);
        $isPlanActive = ($isPlanActive) ? 1 : 0;

        $plan_status = ['plan_id' => attr($plan_id), 'is_plan_active' => $isPlanActive];
        $this->emit_json($plan_status);
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionGetPlanStatus(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_getPlanStatus() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionGetPlanStatus();
    }
}
