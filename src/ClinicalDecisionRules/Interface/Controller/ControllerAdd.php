<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\Controller;

use OpenEMR\ClinicalDecisionRules\Interface\BaseController;

class ControllerAdd extends BaseController
{
    public function __construct()
    {
        parent::__construct();
    }

    public function actionAdd()
    {
        $this->viewBean->_view = "add.php";
    }

    /**
     * @return mixed
     */
    #[\Deprecated('use actionAdd(); a release no earlier than 8.8.0 removes it', since: '8.7.0')]
    public function _action_add() // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- deprecated alias
    {
        return $this->actionAdd();
    }
}
