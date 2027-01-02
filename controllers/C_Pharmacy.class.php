<?php

/**
 * PharmacyController class
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Rx;

use OpenEMR\Core\Controller;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Rx\Pharmacy;

class PharmacyController extends Controller
{
    public $pharmacies;
    public $totalpages;
    private readonly Pharmacy $Pharmacy;

    public function __construct()
    {
        parent::__construct();
        $this->pharmacies = [];
        $this->assign("FORM_ACTION", OEGlobalsBag::getInstance()->get('webroot') . "/controller.php?" . attr($_SERVER['QUERY_STRING']));
        $this->assign("CURRENT_ACTION", OEGlobalsBag::getInstance()->getWebRoot() . "/controller.php?controller=practice_settings&action=pharmacy&");
        $this->assign("STYLE", OEGlobalsBag::getInstance()->get('style'));
        $this->Pharmacy = new Pharmacy();
        $this->totalpages = $this->Pharmacy->totalPages();
    }

    public function default_action(): string
    {
        return $this->list_action();
    }

    public function edit_action($id = "", $patient_id = "")
    {
        if (!(($this->pharmacies[0] ?? null) instanceof Pharmacy)) {
            $this->pharmacies[0] = new Pharmacy($id);
        }

        if (!empty($patient_id)) {
            $this->pharmacies[0]->set_patient_id($patient_id);
            $this->pharmacies[0]->set_provider($this->pharmacies[0]->patient->get_provider());
        }

        $this->assign("pharmacy", $this->pharmacies[0]);
        return $this->fetch(OEGlobalsBag::getInstance()->get('template_dir') . "pharmacies/" . $this->template_mod . "_edit.html");
    }

    public function list_action(): string
    {
        $this->assign("pharmacies", $this->Pharmacy->pharmacies_factory());
        return $this->fetch(OEGlobalsBag::getInstance()->get('template_dir') . "pharmacies/" . $this->template_mod . "_list.html");
    }


    public function edit_action_process()
    {
        if ($_POST['process'] != "true") {
            return;
        }

        $this->pharmacies[0] = is_numeric($_POST['id']) ? new Pharmacy($_POST['id']) : new Pharmacy();

        parent::populate_object($this->pharmacies[0]);
        $this->pharmacies[0]->persist();
        $_POST['process'] = "";
        header('Location:' . OEGlobalsBag::getInstance()->getWebRoot() . "/controller.php?controller=practice_settings&action=pharmacy&sub_action=list");// Z&H
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(PharmacyController::class, 'C_Pharmacy');
