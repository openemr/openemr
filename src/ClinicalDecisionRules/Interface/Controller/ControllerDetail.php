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

    public function _action_view()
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
}
