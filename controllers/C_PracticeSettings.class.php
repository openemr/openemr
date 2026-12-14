<?php

/**
 * Practice Settings controller.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR contributors
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) OpenEMR contributors
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

class C_PracticeSettings extends Controller
{
    public $direction;

    public function __construct()
    {
        parent::__construct();
        $this->assign("FORM_ACTION", OEGlobalsBag::getInstance()->get('webroot') . "/controller.php?" . attr($_SERVER['QUERY_STRING']));
        $this->assign("TOP_ACTION", OEGlobalsBag::getInstance()->get('webroot') . "/controller.php?" . "practice_settings" . "&");
        $this->assign("STYLE", OEGlobalsBag::getInstance()->get('style'));
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->direction = $session->get('language_direction') === 'rtl' ? 'right' : 'left';
    }

    public function default_action($display = ""): string
    {
        $this->assign("display", $display);
        $this->assign("direction", $this->direction);
        return $this->fetch(OEGlobalsBag::getInstance()->get('template_dir') . "practice_settings/" . $this->template_mod . "_list.html");
    }

    public function pharmacy_action($arg): string
    {
        $c = new Controller();
        $fga = func_get_args();
        $fga = array_slice($fga, 1);
        $params = array_merge(['controller' => 'pharmacy', 'action' => $arg], $fga);
        $this->assign("direction", $this->direction);
        $display = $c->dispatch($params);
        $this->assign("ACTION_NAME", xl("Pharmacies"));
        return $this->default_action($display);
    }

    public function insurance_company_action($arg): string
    {
        $c = new Controller();
        $fga = func_get_args();
        $fga = array_slice($fga, 1);
        $params = array_merge(['controller' => 'insurance_company', 'action' => $arg], $fga);
        $display = $c->dispatch($params);
        $this->assign("direction", $this->direction);
        $this->assign("ACTION_NAME", xl("Insurance Companies"));
        return $this->default_action($display);
    }

    public function insurance_numbers_action($arg): string
    {
        $c = new Controller();
        $fga = func_get_args();
        $fga = array_slice($fga, 1);
        $params = array_merge(['controller' => 'insurance_numbers', 'action' => $arg], $fga);
        $display = $c->dispatch($params);
        $this->assign("ACTION_NAME", xl("Insurance Numbers"));
        $this->assign("direction", $this->direction);
        return $this->default_action($display);
    }

    public function document_action($arg): string
    {
        $c = new Controller();
        $fga = func_get_args();
        $fga = array_slice($fga, 1);
        $params = array_merge(['controller' => 'document', 'action' => $arg], $fga);
        $display = $c->dispatch($params);
        $this->assign("ACTION_NAME", xl("Documents"));
        $this->assign("direction", $this->direction);
        return $this->default_action($display);
    }

    public function document_category_action($arg): string
    {
        $c = new Controller();
        $fga = func_get_args();
        $fga = array_slice($fga, 1);
        $params = array_merge(['controller' => 'document_category', 'action' => $arg], $fga);
        $display = $c->dispatch($params);
        $this->assign("ACTION_NAME", xl("Documents"));
        $this->assign("direction", $this->direction);
        return $this->default_action($display);
    }

    public function x12_partner_action($arg): string
    {
        $c = new Controller();
        $fga = func_get_args();
        $fga = array_slice($fga, 1);
        $params = array_merge(['controller' => 'x12_partner', 'action' => $arg], $fga);
        $display = $c->dispatch($params);
        $this->assign("ACTION_NAME", xl("X12 Partners"));
        $this->assign("direction", $this->direction);
        return $this->default_action($display);
    }


    public function hl7_action($arg): string
    {
        $c = new Controller();
        $fga = func_get_args();
        $fga = array_slice($fga, 1);
        $params = array_merge(['controller' => 'hl7', 'action' => $arg], $fga);
        $display = $c->dispatch($params);
        $this->assign("ACTION_NAME", xl("HL7 Viewer"));
        $this->assign("direction", $this->direction);
        return $this->default_action($display);
    }
}
