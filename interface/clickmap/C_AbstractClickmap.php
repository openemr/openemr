<?php

/**
 * This file contains the AbstractClickmapController class, used to control smarty.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) Medical Information Integration, LLC <info@mi-squared.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Forms\Clickmap;

/* for encounter','fileroot','pid','srcdir','style','webroot']
 * remember that include paths are calculated relative to the including script, not this file.
 * to lock the path to this script (so if called from different scripts) use the dirname(FILE) variable
*/

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Controller;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FormService;

require_once(__DIR__ . '/../globals.php');

/**
 * @class AbstractClickmapController
 *
 * @brief This class extends the Controller class, which is used to control the smarty templating engine.
 */
abstract class AbstractClickmapController extends Controller
{
    /**
     * the directory to find our template file in.
     *
     * @var string
     */
    public $template_dir;

    public function __construct()
    {
        parent::__construct();
        $returnurl = 'encounter_top.php';
        $this->template_dir = OEGlobalsBag::getInstance()->getProjectDir() . "/interface/clickmap/template/";
        $this->assign("DONT_SAVE_LINK", OEGlobalsBag::getInstance()->getWebRoot() . "/interface/patient_file/encounter/$returnurl");
        $this->assign("FORM_ACTION", OEGlobalsBag::getInstance()->getWebRoot());
        $this->assign("STYLE", OEGlobalsBag::getInstance()->get('style'));
        $this->assign('CSRF_TOKEN_FORM', CsrfUtils::collectCsrfToken(session: SessionWrapperFactory::getInstance()->getActiveSession()));
    }

    /**
     * @brief Override this abstract function with your implementation of createModel.
     *
     * @param string $form_id An optional id of a form, to populate data from.
     * @return AbstractClickmapModel An AbstractClickmapModel derived Object.
     */
    abstract public function createModel($form_id = "");

    /**
     * @brief Override this abstract function with your implementation of getImage
     *
     * @return string The path to the image backing this form relative to the webroot.
     */
    abstract public function getImage();

    /**
     * @brief Override this abstract function to return the label of the optionlists on this form.
     *
     * @return string The label used for all dropdown boxes on this form.
     */
    abstract public function getOptionsLabel();

    /**
     * @brief Override this abstract function to return a hash of the optionlist (key=>value pairs).
     *
     * @return array A hash of key=>value pairs, representing all the possible options in the dropdown boxes on this form.
     */
    abstract public function getOptionList();

    /**
     * @brief set up the passed in Model object to model the form.
     */
    private function set_context($model)
    {
        $root = OEGlobalsBag::getInstance()->getWebRoot() . "/interface/clickmap";
        $model->saveAction = OEGlobalsBag::getInstance()->getWebRoot() . "/interface/forms/" . $model->getCode() . "/save.php";
        $model->template_dir = $root . "/template";
        $model->image = $this->getImage();
        $optionList = $this->getOptionList();
        $model->optionList = $optionList != null ? json_encode($optionList) : "null";
        $optionsLabel = $this->getOptionsLabel();
        $model->optionsLabel = isset($optionsLabel) ? "'" . $optionsLabel . "'" : "null";

        $data = $model->get_data();
        // The template prints this into its script as is.
        $model->data = is_string($data) && $data !== '' ? js_escape($data) : 'null';
        $model->hideNav = "false";
    }

    /**
     * @brief generate an html document from the 'new form' template
     * @return string
     */
    public function default_action(): string
    {
        $model = $this->createModel();
        $this->assign("form", $model);
        $this->set_context($model);
        $this->assign("reportMode", false);
        return $this->fetch($this->template_dir . $this->template_mod . "_new.html");
    }

    /**
     * @brief generate an html document from the 'new form' template, populated with form data from the passed in form_id.
     * @param string $form_id The id of the form to populate data from.
     * @return string
     */
    public function view_action($form_id)
    {
        $model = $this->createModel($form_id);
        $this->assign("form", $model);
        $this->set_context($model);
        $this->assign("reportMode", false);
        return $this->fetch($this->template_dir . $this->template_mod . "_new.html");
    }

    /**
     * @brief generate a fragment of an HTML document from the 'new form' template, populated with form data from the passed in form_id.
     * @param string $form_id The id of the form to populate data from.
     * @return string
     */
    public function report_action($form_id)
    {
        $model = $this->createModel($form_id);
        $this->assign("form", $model);
        $this->set_context($model);
        $model->hideNav = "true";
        $this->assign("reportMode", true);
        return $this->fetch($this->template_dir . $this->template_mod . "_new.html");
    }

    /**
     * @brief called to store the submitted form's contents to the database, adding the form to the encounter if necissary.
     */
    public function default_action_process()
    {
        $request = CurrentRequest::get()->request;
        if (InputString::of($request, 'process') !== 'true') {
            return;
        }

        $formDir = $this->createModel()->getCode();
        // An empty or missing id adds a form.
        $formId = EncounterFormAccess::requireRequestId($request, 'id', $formDir);
        EncounterFormAccess::assertFormBelongsToSessionPatient($formId, $formDir);

        $model = $formId > 0 ? $this->createModel((string) $formId) : $this->createModel();
        // populate_object() takes a reference, which would lose the model's type.
        $populated = $model;
        parent::populate_object($populated);
        EncounterFormAccess::requireUnchangedFormId($model->get_id(), $formId, $formDir);
        EncounterFormAccess::applySessionPidToForm($model);
        $model->persist();
        if (OEGlobalsBag::getInstance()->get('encounter') == "") {
            OEGlobalsBag::getInstance()->set('encounter', date("Ymd"));
        }

        if ($formId === 0) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            (new FormService())->addForm(
                OEGlobalsBag::getInstance()->get('encounter'),
                $model->getTitle(),
                $model->id,
                $formDir,
                OEGlobalsBag::getInstance()->get('pid'),
                $session->get('userauthorized')
            );
            $_POST['process'] = "";
        }
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(AbstractClickmapController::class, 'C_AbstractClickmap');
