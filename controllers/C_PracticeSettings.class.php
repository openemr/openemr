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

namespace OpenEMR\Core;

use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Controller;
use OpenEMR\Core\OEGlobalsBag;

class PracticeSettingsController extends Controller
{
    public $direction;

    public function __construct()
    {
        parent::__construct();
        $this->assign("FORM_ACTION", OEGlobalsBag::getInstance()->get('webroot') . "/controller.php?" . attr($_SERVER['QUERY_STRING']));
        $this->assign("TOP_ACTION", OEGlobalsBag::getInstance()->getWebRoot() . "/controller.php?controller=practice_settings&action=");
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

    public function pharmacy_action($arg, mixed ...$extraParams): string
    {
        $c = new Controller();
        $params = array_merge(['controller' => 'pharmacy', 'action' => $arg], $extraParams);
        $this->assign("direction", $this->direction);
        $display = $c->dispatch($params);
        $this->assign("ACTION_NAME", xl("Pharmacies"));
        return $this->default_action($display);
    }

    public function insurance_company_action($arg, mixed ...$extraParams): string
    {
        $c = new Controller();
        $params = array_merge(['controller' => 'insurance_company', 'action' => $arg], $extraParams);
        $display = $c->dispatch($params);
        $this->assign("direction", $this->direction);
        $this->assign("ACTION_NAME", xl("Insurance Companies"));
        return $this->default_action($display);
    }

    public function insurance_numbers_action($arg, mixed ...$extraParams): string
    {
        $c = new Controller();
        $params = array_merge(['controller' => 'insurance_numbers', 'action' => $arg], $extraParams);
        $display = $c->dispatch($params);
        $this->assign("ACTION_NAME", xl("Insurance Numbers"));
        $this->assign("direction", $this->direction);
        return $this->default_action($display);
    }

    public function document_action($arg, mixed ...$extraParams): string
    {
        $c = new Controller();
        $params = array_merge(['controller' => 'document', 'action' => $arg], $extraParams);
        $display = $c->dispatch($params);
        $this->assign("ACTION_NAME", xl("Documents"));
        $this->assign("direction", $this->direction);
        return $this->default_action($display);
    }

    public function document_category_action($arg, mixed ...$extraParams): string
    {
        $c = new Controller();
        $params = array_merge(['controller' => 'document_category', 'action' => $arg], $extraParams);
        $display = $c->dispatch($params);
        $this->assign("ACTION_NAME", xl("Documents"));
        $this->assign("direction", $this->direction);
        return $this->default_action($display);
    }

    public function x12_partner_action($arg, mixed ...$extraParams): string
    {
        $c = new Controller();
        $params = array_merge(['controller' => 'x12_partner', 'action' => $arg], $extraParams);
        $display = $c->dispatch($params);
        $this->assign("ACTION_NAME", xl("X12 Partners"));
        $this->assign("direction", $this->direction);
        return $this->default_action($display);
    }


    public function hl7_action($arg, mixed ...$extraParams): string
    {
        $c = new Controller();
        $params = array_merge(['controller' => 'hl7', 'action' => $arg], $extraParams);
        $display = $c->dispatch($params);
        $this->assign("ACTION_NAME", xl("HL7 Viewer"));
        $this->assign("direction", $this->direction);
        return $this->default_action($display);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(PracticeSettingsController::class, 'C_PracticeSettings');
