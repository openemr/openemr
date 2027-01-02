<?php

/**
 * Insurance company practice settings controller.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing;

use OpenEMR\Billing\InsuranceCompany;
use OpenEMR\Billing\X12Partner;
use OpenEMR\Core\Controller;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\InsuranceCompanyService;

class InsuranceCompanyController extends Controller
{
    public $icompanies;
    public $InsuranceCompany;

    public function __construct()
    {
        parent::__construct();
        $this->icompanies = [];
        $this->template_dir = __DIR__ . "/templates/insurance_companies/";
        $this->assign("FORM_ACTION", OEGlobalsBag::getInstance()->get('webroot') . "/controller.php?" . attr($_SERVER['QUERY_STRING']));
        $this->assign("CURRENT_ACTION", OEGlobalsBag::getInstance()->getWebRoot() . "/controller.php?controller=practice_settings&action=insurance_company&");
        $this->assign("STYLE", OEGlobalsBag::getInstance()->get('style'));
        $this->assign("SUPPORT_ENCOUNTER_CLAIMS", OEGlobalsBag::getInstance()->getBoolean('support_encounter_claims'));
        $this->assign("SUPPORT_ELIGIBILITY_REQUESTS", OEGlobalsBag::getInstance()->getBoolean('enable_eligibility_requests'));
        $this->InsuranceCompany = new InsuranceCompany();
    }

    public function default_action(): string
    {
        return $this->list_action();
    }

    public function edit_action($id = "", $patient_id = "")
    {
        if (!(($this->icompanies[0] ?? null) instanceof InsuranceCompany)) {
            $this->icompanies[0] = new InsuranceCompany($id);
        }

        $x = new X12Partner();
        $this->assign("x12_partners", $x->utilityArray($x->x12_partner_factory()));

        $this->assign("insurancecompany", $this->icompanies[0]);
        return $this->fetch(OEGlobalsBag::getInstance()->get('template_dir') . "insurance_companies/" . $this->template_mod . "_edit.html");
    }

    public function list_action(): string
    {
        $insuranceCompanyService = new InsuranceCompanyService();
        $results = $insuranceCompanyService->search([]);
        $iCompanies = [];
        if ($results->hasData()) {
            foreach ($results->getData() as $record) {
                $company = [
                    'id' => $record['id'],
                    'name' => $record['name'],
                    'line1' => $record['line1'],
                    'line2' => $record['line2'],
                    'city' => $record['city'],
                    'state' => $record['state'],
                    'zip' => $record['zip'],
                    'phone' => $record['work_number'],
                    'fax' => $record['fax_number'],
                    'cms_id' => $record['cms_id'],
                    'x12_default_partner_name' => $record['x12_default_partner_name'],
                    'inactive' => $record['inactive']
                ];
                $iCompanies[] = $company;
            }
            usort($iCompanies, fn(array $a, array $b): int => strcasecmp($a['name'] ?? '', $b['name'] ?? ''));
        }
        $templateVars = [
            'CURRENT_ACTION' => OEGlobalsBag::getInstance()->getWebRoot() . "/controller.php?controller=practice_settings&action=insurance_company&"
            ,'icompanies' => $iCompanies
        ];

        return $this->twig->render('insurance_companies/general_list.html.twig', $templateVars);
    }


    public function edit_action_process()
    {
        if ($_POST['process'] != "true") {
            return;
        }

        $this->icompanies[0] = is_numeric($_POST['id']) ? new InsuranceCompany($_POST['id']) : new InsuranceCompany();

        self::populate_object($this->icompanies[0]);

        $this->icompanies[0]->persist();
        $this->icompanies[0]->populate();

        $_POST['process'] = "";
        header('Location:' . OEGlobalsBag::getInstance()->getWebRoot() . "/controller.php?controller=practice_settings&action=insurance_company&sub_action=list");//Z&H
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(InsuranceCompanyController::class, 'C_InsuranceCompany');
