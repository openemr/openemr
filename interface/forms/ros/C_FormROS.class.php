<?php

/**
 * ROS form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Forms\Ros;

if (!defined('OPENEMR_GLOBALS_LOADED')) {
    http_response_code(404);
    exit();
}

require_once("FormROS.class.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Forms\FormActionBarSettings;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Controller;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FormService;

class FormRosController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $returnurl = 'encounter_top.php';
        $this->template_dir = __DIR__ . "/templates/ros/";
        $this->assign("FORM_ACTION", OEGlobalsBag::getInstance()->getWebRoot());
        $this->assign("DONT_SAVE_LINK", FormActionBarSettings::EXIT_URL);
        $this->assign("STYLE", OEGlobalsBag::getInstance()->get('style'));
        $this->assign("CSRF_TOKEN_FORM", CsrfUtils::collectCsrfToken(session: $session));
    }

    public function default_action(): string
    {
        $ros = new FormROS();
        $this->assign("form", $ros);
        return $this->fetch($this->template_dir . $this->template_mod . "_new.html");
    }

    public function view_action(int|false|null $form_id): string
    {
        $formId = is_int($form_id) && $form_id >= 0 ? $form_id : 0;
        EncounterFormAccess::assertFormBelongsToSessionPatient($formId, 'ros');

        $ros = $formId > 0 ? new FormROS($formId) : new FormROS();

        $this->assign("form", $ros);
        return $this->fetch($this->template_dir . $this->template_mod . "_new.html");
    }

    public function default_action_process()
    {
        if ($_POST['process'] != "true") {
            return;
        }

        // An empty or missing id adds a form.
        $formId = EncounterFormAccess::requireRequestId(CurrentRequest::get()->request, 'id', 'ros');
        EncounterFormAccess::assertFormBelongsToSessionPatient($formId, 'ros');

        $form = $formId > 0 ? new FormROS($formId) : new FormROS();
        $this->form = $form;

        parent::populate_object($this->form);
        EncounterFormAccess::requireUnchangedFormId($form->get_id(), $formId, 'ros');
        EncounterFormAccess::applySessionPidToForm($form);
        $form->persist();

        if (OEGlobalsBag::getInstance()->get('encounter') == "") {
            OEGlobalsBag::getInstance()->set('encounter', date("Ymd"));
        }

        if ($formId === 0) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            (new FormService())->addForm(OEGlobalsBag::getInstance()->get('encounter'), "Review Of Systems", $form->id, "ros", OEGlobalsBag::getInstance()->get('pid'), $session->get('userauthorized'));
            $_POST['process'] = "";
        }

        return;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(FormRosController::class, 'C_FormROS');
