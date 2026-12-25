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

    public function _action_add()
    {
        $this->viewBean->_view = "add.php";
    }
}
