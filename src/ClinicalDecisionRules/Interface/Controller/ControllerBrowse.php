<?php

/**
 * Clinical decision rules browse controller.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squared.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squared.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\Controller;

use OpenEMR\ClinicalDecisionRules\Interface\BaseController;
use OpenEMR\ClinicalDecisionRules\Interface\Common;
use OpenEMR\ClinicalDecisionRules\Interface\RuleTemplateExtension;

require_once(Common::src_dir() . "/clinical_rules.php");

class ControllerBrowse extends BaseController
{
    public function __construct()
    {
        parent::__construct();
    }

    public function actionList()
    {
        $this->set_view("list.php");
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionList(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_list() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionList();
    }

    public function actionPlansConfig()
    {
        $this->set_view("plans_config.php");
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionPlansConfig(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_plans_config() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionPlansConfig();
    }

    /**
     * Emits the rule rows as JSON for the rules list (list.js requests browse!getrows).
     */
    public function actionGetRows()
    {
        $rows = [];

        $rules = resolve_rules_sql('', '0', true);
        foreach ($rules as $rowRule) {
            $title = RuleTemplateExtension::getLabel($rowRule['id'], 'clinical_rules');
            $type = xl("Reminder");

            $row = [
                "title" => $title,
                "type" => $type,
                "id" => $rowRule['id']
            ];
            $rows[] = $row;
        }

        $this->emit_json($rows);
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionGetRows(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_getrows() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionGetRows();
    }
}
