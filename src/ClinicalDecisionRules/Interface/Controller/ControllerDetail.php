<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\Controller;

use OpenEMR\ClinicalDecisionRules\Interface\BaseController;
use OpenEMR\ClinicalDecisionRules\Interface\Common;

class ControllerDetail extends BaseController
{
    public function __construct()
    {
        parent::__construct();
    }

    public function actionView()
    {
        $ruleId = Common::get('id');
        $rule = $this->getRuleManager()->getRule($ruleId);
        if (is_null($rule)) {
            $this->redirect("index.php?action=browse!list");
        } else {
            $default_message = xl("The source attribute value is unknown or the DSI developer did not provide any information for this field");
            $rule->updateEmptySourceAttributesWithDefaultMessage($default_message);
            $this->viewBean->rule = $rule;
            $this->set_view("view.php");
        }
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionView(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_view() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionView();
    }
}
