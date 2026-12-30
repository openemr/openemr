<?php

/**
 * Shows a clinical decision rule for review and records feedback on it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2024 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\Controller;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\ClinicalDecisionRules\Interface\BaseController;
use OpenEMR\ClinicalDecisionRules\Interface\Common;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\Rule;
use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfInvalidException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ControllerReview extends BaseController
{
    const ERROR_MESSAGE_INVALID = 'feedback_invalid';
    const ERROR_MESSAGE_SUCCESS = 'feedback_success';
    const ERROR_MESSAGE_FAILED = 'feedback_failed';
    public function __construct()
    {
        parent::__construct();
    }

    public function actionView()
    {
        $ruleId = Common::get('rule_id');
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $pid = $session->get('pid'); // don't trust the pid in the URL

        if (!AclMain::aclCheckCore('patients', 'med')) {
            throw new AccessDeniedException("patients", "med", "Invalid ACL access to CDR review");
        }

        if ($pid == null) {
            throw new NotFoundHttpException("Patient ID not found");
        }

        if (!CsrfUtils::verifyCsrfToken(Common::get("csrf_token_form"), session: $session)) {
            throw new CsrfInvalidException("Invalid CSRF token");
        }
        // first try to grab the more specific rule in case this is a custom rule, then grab the generic one
        $rule = $this->getRuleManager()->getRule($ruleId, $pid);
        if (is_null($rule)) {
            // check for empty baseline rule
            $rule = $this->getRuleManager()->getRule($ruleId);
            if (is_null($rule)) {
                throw new NotFoundHttpException("Rule not found");
            }
        }
        $default_message = xl("Unknown");
        $rule->updateEmptySourceAttributesWithDefaultMessage($default_message);

        $this->viewBean->rule = $rule;
        $this->viewBean->canEdit = AclMain::aclCheckCore("admin", "super");
        $this->viewBean->message = Common::get('message');
        $this->set_view("view.php");
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionView(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_view() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionView();
    }

    public function actionSubmitFeedback()
    {
        if (!AclMain::aclCheckCore('patients', 'med')) {
            throw new AccessDeniedException("patients", "med", "Invalid ACL access to CDR review");
        }

        $ruleId = Common::post('rule_id');
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $pid = $session->get('pid'); // don't trust the pid in the URL

        if ($pid == null) {
            throw new NotFoundHttpException("Patient ID not found");
        }

        if (!CsrfUtils::verifyCsrfToken(Common::post("csrf_token"), session: $session)) {
            throw new CsrfInvalidException("Invalid CSRF token");
        }
        // first try to grab the more specific rule in case this is a custom rule, then grab the generic one
        $rule = $this->getRuleManager()->getRule($ruleId, $pid);
        if (is_null($rule)) {
            // check for empty baseline rule
            $rule = $this->getRuleManager()->getRule($ruleId);
            if (is_null($rule)) {
                throw new NotFoundHttpException("Rule not found");
            }
        }
        $rule->setFeedback(Common::post('feedback'));
        // note some browser implementations appear to screw up on html maxlength attribute due to line breaks and other weird characters
        // so we need to check the length here, but note that the client side may see a different length in certain edge cases.
        if (mb_strlen((string) $rule->getFeedback()) > 2048) {
            ServiceContainer::getLogger()->error("Rule {ruleId} feedback length exceeded, client side should have caught this", ['ruleId' => $ruleId]);
            return $this->redirect($this->reviewViewUrl($ruleId, $pid, $session, self::ERROR_MESSAGE_INVALID));
        }
        $this->viewBean->rule = $rule;

        $sqlCategory = "SELECT `value`,`new_value`, `category` FROM `clinical_rules_log` " .
            "WHERE `category` = ? AND `pid` = ? AND `uid` = ? " .
            "ORDER BY `id` DESC LIMIT 1";

        $authUserID = $session->get('authUserID');
        $combinedSql = "(" . $sqlCategory . ") UNION (" . $sqlCategory . ") ORDER BY `category`";
        $data = QueryUtils::fetchRecords($combinedSql, ['clinical_reminder_widget', $pid, $authUserID
        , 'active_reminder_popup', $pid, $authUserID]);
        $deserializeData = [];
        foreach ($data as $record) {
            $record['valueArray'] = json_decode((string) $record['value'], true);
            $deserializeData[] = $record;
        }
        $clinicalRuleLog = $this->findClinicalRuleLog($deserializeData, $rule);
        if (!empty($clinicalRuleLog)) {
            $this->insertFeedbackForClinicalRuleLog($clinicalRuleLog, $rule, $pid, $authUserID);
            return $this->redirect($this->reviewViewUrl($ruleId, $pid, $session, self::ERROR_MESSAGE_SUCCESS));
        } else {
            // TODO: if there is no feedback... we never should have gotten here... log an error and throw an exception
            ServiceContainer::getLogger()->error("No rule {ruleId} found in clinical rule log. This should never have been reached", ['ruleId' => $ruleId]);
            return $this->redirect($this->reviewViewUrl($ruleId, $pid, $session, self::ERROR_MESSAGE_FAILED));
        }
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionSubmitFeedback(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_submit_feedback() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionSubmitFeedback();
    }

    /**
     * @param string|string[] $ruleId
     */
    private function reviewViewUrl(string|array $ruleId, mixed $pid, SessionInterface $session, string $message): string
    {
        return 'index.php?' . QueryString::buildUntyped([
            'action' => 'review!view',
            'rule_id' => $ruleId,
            'pid' => $pid,
            'csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session),
            'message' => $message,
        ]);
    }

    private function findClinicalRuleLog(array $data, Rule $rule)
    {
        // note this assumes the rule_id is NEVER a substring of the JSON structure of value itself other than the actual rule id
        $otherMatchingRow = null;
        foreach ($data as $row) {
            foreach ($row['valueArray'] as $ruleItem) {
                if ($ruleItem['rule_id'] === $rule->id) {
                    if ($row['category'] == 'clinical_reminder_widget') {
                        return $row;
                    } else {
                        $otherMatchingRow = $row;
                    }
                }
            }
        }
        // if we have a matching row, but it's not the clinical_reminder_widget row, return that one
        return $otherMatchingRow;
    }

    private function insertFeedbackForClinicalRuleLog(array $clinicalRuleLog, Rule $rule, $patientId, $userId)
    {
        $updatedValueArray = [];
        foreach ($clinicalRuleLog['valueArray'] as $key => $ruleItem) {
            if ($ruleItem['rule_id'] === $rule->id) {
                $ruleItem['feedback'] = !empty($rule->getFeedback()) ? $rule->getFeedback() : null;
            }
            $updatedValueArray[$key] = $ruleItem;
        }

        // this seems counter-intuitive but we are adding feedback on the EXISTING rules, not adding any new rules
        // the system behavior will add new alerts/rules if the 'new_value' has any rules in the JSON, so we don't need to do that here
        $updatedValue = json_encode($updatedValueArray);
        $newValue = '';
        sqlStatement("INSERT INTO `clinical_rules_log` " .
            "(`date`,`pid`,`uid`,`category`,`value`,`new_value`) " .
            "VALUES (NOW(),?,?,?,?,?)", [$patientId,$userId,$clinicalRuleLog['category'], $updatedValue,$newValue]);
    }
}
