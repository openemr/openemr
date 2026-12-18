<?php

/**
 * C_Prescription class
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Roberto Vasquez <robertogagliotta@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2015 Roberto Vasquez <robertogagliotta@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->get('fileroot') . "/library/options.inc.php");

use GuzzleHttp\Exception\GuzzleException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\FormActionBarSettings;
use OpenEMR\Common\Http\oeHttp;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Rx\RxList;
use OpenEMR\Services\CodeTypesService;
use OpenEMR\Services\DrugSalesService;
use OpenEMR\Services\PatientIssuesService;
use OpenEMR\Services\Utils\DateFormatterUtils;

class C_Prescription extends Controller
{
    public $pconfig;
    public $providerid = 0;
    public $is_faxing = false;
    public $is_print_to_fax = false;
    public $RxList;
    /**
     * @var Prescription[]
     */
    public $prescriptions;
    public CodeTypesService $codeTypesService;

    public function getCodeTypesService()
    {
        $this->codeTypesService ??= new CodeTypesService();
        return $this->codeTypesService;
    }

    public function __construct()
    {
        parent::__construct();
        $this->assign("TOP_ACTION", OEGlobalsBag::getInstance()->get('webroot') . "/controller.php?" . "prescription" . "&");
        $this->assign("STYLE", OEGlobalsBag::getInstance()->get('style'));
        $this->assign("WEIGHT_LOSS_CLINIC", OEGlobalsBag::getInstance()->get('weight_loss_clinic'));
        $this->assign("SIMPLIFIED_PRESCRIPTIONS", OEGlobalsBag::getInstance()->get('simplified_prescriptions') === '1');
        $this->pconfig = OEGlobalsBag::getInstance()->get('oer_config')['prescriptions'];
        $this->RxList = new RxList();
        // test if rxnorm available for lookups.
        $rxn = sqlQuery("SELECT table_name FROM information_schema.tables WHERE table_name = 'RXNCONSO' OR table_name = 'rxconso'");
        $rxcui = sqlQuery("SELECT ct_id FROM `code_types` WHERE `ct_key` = ? AND `ct_active` = 1", ['RXCUI']);
        $this->assign("RXNORMS_AVAILABLE", !empty($rxn));
        $this->assign("RXCUI_AVAILABLE", !empty($rxcui));
        // Assign the CSRF_TOKEN_FORM
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->assign("CSRF_TOKEN_FORM", CsrfUtils::collectCsrfToken(session: $session));

        if (OEGlobalsBag::getInstance()->get('inhouse_pharmacy')) {
            // Make an array of drug IDs and selectors for the template.
            $drug_array_values = [0];
            $drug_array_output = ["-- " . xl('or select from inventory') . " --"];
            $drug_attributes = '';

            $res = sqlStatement("SELECT d.name, d.ndc_number, d.form, d.size, " .
                "d.unit, d.route, d.substitute, t.drug_id, t.selector, t.dosage, " .
                "t.period, t.quantity, t.refills, d.drug_code " .
                "FROM drug_templates AS t, drugs AS d WHERE " .
                "d.drug_id = t.drug_id ORDER BY t.selector");

            while ($row = sqlFetchArray($res)) {
                $tmp_output = $row['selector'];
                if ($row['ndc_number']) {
                    $tmp_output .= ' [' . $row['ndc_number'] . ']';
                }

                $drug_array_values[] = $row['drug_id'];
                $drug_array_output[] = $tmp_output;
                if ($drug_attributes) {
                    $drug_attributes .= ',';
                }

                $drug_attributes .=    "["  .
                    js_escape($row['name'])       . ","  . //  0
                    js_escape($row['form'])       . ","  . //  1
                    js_escape($row['dosage'])     . "," . //  2
                    js_escape($row['size'])       . ","  . //  3
                    js_escape($row['unit'])       . ","   . //  4
                    js_escape($row['route'])      . ","   . //  5
                    js_escape($row['period'])     . ","   . //  6
                    js_escape($row['substitute']) . ","   . //  7
                    js_escape($row['quantity'])   . ","   . //  8
                    js_escape($row['refills'])    . ","   . //  9
                    js_escape($row['quantity'])   . ","   . //  10 quantity per_refill
                    js_escape($row['drug_code'])  . "]";    //  11 rxnorm drug code
            }

            $this->assign("dispenseEnabled", true);
            $this->assign("defaultPharmacySupplyType", "FF");
            $this->assign("DRUG_ARRAY_VALUES", $drug_array_values);
            $this->assign("DRUG_ARRAY_OUTPUT", $drug_array_output);
            $this->assign("DRUG_ATTRIBUTES", $drug_attributes);

            // add in the pharmacy dispense type
        }
    }

    public function default_action(): string
    {
        $prescription = $this->prescriptions[0];
        $this->assign("prescription", $prescription);
        $vars = $this->getTemplateVars();
        $vars['enable_amc_prompting'] = OEGlobalsBag::getInstance()->getBoolean('enable_amc_prompting');
        $vars['weno_rx_enable'] = OEGlobalsBag::getInstance()->get('weno_rx_enable') ?? false;
        $vars['topActionBarDisplay'] = FormActionBarSettings::shouldDisplayTopActionBar();
        $vars['bottomActionBarDisplay'] = FormActionBarSettings::shouldDisplayBottomActionBar();

        if (OEGlobalsBag::getInstance()->getBoolean('enable_amc_prompting')) {
            $vars['amcCollectReturnFlag'] = amcCollect('e_prescribe_amc', $prescription->patient->id, 'prescriptions', $prescription->id);
            $vars['amcCollectReturnFormulary'] = amcCollect('e_prescribe_chk_formulary_amc', $prescription->patient->id, 'prescriptions', $prescription->id);
            $vars['amcCollectReturnControlledSubstances'] = amcCollect('e_prescribe_cont_subst_amc', $prescription->patient->id, 'prescriptions', $prescription->id);
        }
        return $this->twig->render("prescription/" . $this->template_mod . "_edit.html.twig", $vars);
    }

    public function edit_action($id = "", $patient_id = ""): string
    {
        if (!(($this->prescriptions[0] ?? null) instanceof Prescription)) {
            $this->prescriptions[0] = new Prescription($id);
        }

        if (!empty($patient_id)) {
            $this->prescriptions[0]->set_patient_id($patient_id);
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();

        $urlCodes = $this->getCodeTypesService()->collectCodeTypes("diagnosis", "csv");
        $url = OEGlobalsBag::getInstance()->get('webroot') . '/interface/patient_file/encounter/select_codes.php?codetype=' . urlencode((string) $urlCodes);
        $this->assign('diagnosisCodes', $this->getDiagnosisCodesList($this->prescriptions[0]));
        $this->assign("addCodeUrl", $url);

        $this->assign("GBL_CURRENCY_SYMBOL", OEGlobalsBag::getInstance()->getString('gbl_currency_symbol'));

        // If quantity to dispense is not already set from a POST, set its
        // default value.
        if (! $this->getTemplateVars('DISP_QUANTITY')) {
            $this->assign('DISP_QUANTITY', $this->prescriptions[0]->quantity);
        }
        $defaultEncounterId = $this->prescriptions[0]->get_encounter() ?? $session->get('encounter') ?? '';
        $this->assign("defaultEncounterId", $defaultEncounterId);

        // Track whether this is a new prescription (no ID yet) - affects dispense behavior
        $isNewPrescription = empty($this->prescriptions[0]->id);
        $this->assign("isNewPrescription", $isNewPrescription);

        return $this->default_action();
    }

    public function list_action($id, $sort = "", $printPrescriptionId = null)
    {
        if (empty($id)) {
            $this->function_argument_error();
            exit;
        }

        if (!empty($sort)) {
            $this->assign("prescriptions", Prescription::prescriptions_factory($id, $sort));
        } else {
            $this->assign("prescriptions", Prescription::prescriptions_factory($id));
        }

        // Collect interactions if the global is turned on
        if (OEGlobalsBag::getInstance()->getBoolean('rx_show_drug_drug')) {
            $interaction = "";
            // Ensure RxNorm installed
            $rxn = sqlQuery("SELECT table_name FROM information_schema.tables WHERE table_name = 'RXNCONSO' OR table_name = 'rxconso'");
            if ($rxn === false) {
                $interaction = xlt("Could not find RxNorm Table! Please install.");
            } else {
                //   Grab medication list from prescriptions list and load into array
                $pid = OEGlobalsBag::getInstance()->get('pid');
                $medList = sqlStatement("SELECT drug FROM prescriptions WHERE active = 1 AND patient_id = ?", [$pid]);
                // escape_table_name() on a literal handles case-insensitive table name matching.
                $tbl_rxnconso = escape_table_name('RXNCONSO');
                $nameList = [];
                while ($name = sqlFetchArray($medList)) {
                    $drug = explode(" ", (string) $name['drug']);
                    $rXn = sqlQuery("SELECT `rxcui` FROM " . $tbl_rxnconso . " WHERE `str` LIKE ?", ["%" . $drug[0] . "%"]);
                    $nameList[] = $rXn['rxcui'];
                }
                if (count($nameList) < 2) {
                    $interaction = xlt("Need more than one drug.");
                } else {
                    // If there are drugs to compare, collect the data
                    // (array_filter removes empty items)
                    $rxcui_list = implode("+", array_filter($nameList));
                    $interactionFailureMessage = xlt('Drug interactions could not be checked. Please verify these medications using another source.');
                    try {
                        // Unable to urlencode the $rxcui, since this breaks the + items on call to rxnav.nlm.nih.gov; so need to include it in the path
                        $response = oeHttp::get('https://rxnav.nlm.nih.gov/REST/interaction/list.json?rxcuis=' . $rxcui_list);
                        if ($response->status() < 200 || $response->status() >= 300) {
                            $interaction = $interactionFailureMessage;
                        } else {
                            $interactionTypes = $this->getDrugInteractionTypes($response->body());
                            if ($interactionTypes === null) {
                                $interaction = $interactionFailureMessage;
                            } elseif ($interactionTypes === []) {
                                $interaction = xlt('No interactions found');
                            } else {
                                foreach ($interactionTypes as $displayValues) {
                                    $interaction .= '<div class="alert alert-danger">';
                                    $interaction .= xlt('Comment') . ":" . text($displayValues['comment']) . "<br />";
                                    $interaction .= xlt('Drug1 Name{{Drug1 Interaction}}') . ":" . text($displayValues['drug1Name']) . "<br />";
                                    $interaction .= xlt('Drug2 Name{{Drug2 Interaction}}') . ":" . text($displayValues['drug2Name']) . "<br />";
                                    $interaction .= xlt('Severity') . ":" . text($displayValues['severity']) . "<br />";
                                    $interaction .= xlt('Description') . ":" . text($displayValues['description']);
                                    $interaction .= '</div>';
                                }
                            }
                        }
                    } catch (GuzzleException) {
                        $interaction = $interactionFailureMessage;
                    }
                }
            }
            $this->assign("INTERACTION", $interaction);
        }

        // flag to indicate the CAMOS form is registered and active
        $this->assign("CAMOS_FORM", isRegistered("CAMOS"));

        $vars = $this->getTemplateVars();
        $vars['pid'] = $id;
        $vars['rx_send_email'] = OEGlobalsBag::getInstance()->getBoolean('rx_send_email');
        $vars['rx_show_drug_drug'] = OEGlobalsBag::getInstance()->getBoolean('rx_show_drug_drug');
        $vars['rx_zend_pdf_template'] = OEGlobalsBag::getInstance()->getBoolean('rx_zend_pdf_template');
        $vars['baseModDir'] = OEGlobalsBag::getInstance()->get('baseModDir') ?? '';
        $vars['zendModDir'] = OEGlobalsBag::getInstance()->get('zendModDir') ?? '';
        $vars['printm'] = null; // TODO: figure out where printm is used or defined
        $vars['rx_zend_pdf_action'] = OEGlobalsBag::getInstance()->getString('rx_zend_pdf_action') ?? '';
        $vars['rx_zend_html_template'] = OEGlobalsBag::getInstance()->getBoolean('rx_zend_html_template');
        $vars['rx_zend_html_action'] = OEGlobalsBag::getInstance()->getString('rx_zend_pdf_action') ?? '';
        $vars['rx_use_fax_template'] = OEGlobalsBag::getInstance()->getBoolean('rx_use_fax_template');
        $vars['rx_send_email'] = OEGlobalsBag::getInstance()->getBoolean('rx_send_email');
        $vars['faxSignatureMissing'] = false;
        if (!($this->pconfig['use_signature'] && $this->current_user_has_signature())) {
            $vars['faxSignatureMissing'] = true;
        }
        // Pass prescription ID to auto-print on page load (used by Save and Print workflow)
        $vars['printPrescriptionId'] = $printPrescriptionId;
        echo $this->twig->render("prescription/" . $this->template_mod . "_list.html.twig", $vars);
    }

    /**
     * @return list<array{comment: string, drug1Name: string, drug2Name: string, severity: string, description: string}>|null
     */
    private function getDrugInteractionTypes(string $responseBody): ?array
    {
        $json = json_decode($responseBody);
        if (
            json_last_error() !== JSON_ERROR_NONE
            || !($json instanceof \stdClass)
            || !isset($json->fullInteractionTypeGroup)
            || !is_array($json->fullInteractionTypeGroup)
        ) {
            return null;
        }

        if ($json->fullInteractionTypeGroup === []) {
            return [];
        }

        $firstGroup = $json->fullInteractionTypeGroup[0] ?? null;
        if (
            !($firstGroup instanceof \stdClass)
            || !isset($firstGroup->fullInteractionType)
            || !is_array($firstGroup->fullInteractionType)
        ) {
            return null;
        }

        $displayItems = [];
        foreach ($firstGroup->fullInteractionType as $item) {
            $displayValues = $this->getDrugInteractionDisplayValues($item);
            if ($displayValues === null) {
                return null;
            }
            $displayItems[] = $displayValues;
        }

        return $displayItems;
    }

    /**
     * @return array{comment: string, drug1Name: string, drug2Name: string, severity: string, description: string}|null
     */
    private function getDrugInteractionDisplayValues(mixed $item): ?array
    {
        if (!($item instanceof \stdClass)) {
            return null;
        }

        $comment = $item->comment ?? null;
        if (!is_string($comment)) {
            return null;
        }

        $minConcept = $item->minConcept ?? null;
        if (!is_array($minConcept)) {
            return null;
        }

        $firstConcept = $minConcept[0] ?? null;
        $secondConcept = $minConcept[1] ?? null;
        if (!($firstConcept instanceof \stdClass) || !($secondConcept instanceof \stdClass)) {
            return null;
        }

        $firstDrugName = $firstConcept->name ?? null;
        $secondDrugName = $secondConcept->name ?? null;
        if (!is_string($firstDrugName) || !is_string($secondDrugName)) {
            return null;
        }

        $interactionPair = $item->interactionPair ?? null;
        if (!is_array($interactionPair)) {
            return null;
        }

        $firstInteraction = $interactionPair[0] ?? null;
        if (!($firstInteraction instanceof \stdClass)) {
            return null;
        }

        $severity = $firstInteraction->severity ?? null;
        $description = $firstInteraction->description ?? null;
        if (!is_string($severity) || !is_string($description)) {
            return null;
        }

        return [
            'comment' => $comment,
            'drug1Name' => $firstDrugName,
            'drug2Name' => $secondDrugName,
            'severity' => $severity,
            'description' => $description,
        ];
    }

    public function block_action($id, $sort = "")
    {
        if (empty($id)) {
            $this->function_argument_error();
            exit;
        }

        if (!empty($sort)) {
            $this->assign("prescriptions", Prescription::prescriptions_factory($id, $sort));
        } else {
            $this->assign("prescriptions", Prescription::prescriptions_factory($id));
        }

        $this->display(OEGlobalsBag::getInstance()->get('template_dir') . "prescription/" . $this->template_mod . "_block.html");
    }

    /**
     * TODO: remove this function in a future expansion.
     * @deprecated As far as we can see this function isn't used
     * @return void
     * @throws SmartyException
     */
    public function fragment_action($id, $sort = "")
    {
        if (empty($id)) {
            $this->function_argument_error();
            exit;
        }

        if (!empty($sort)) {
            $this->assign("prescriptions", Prescription::prescriptions_factory($id, $sort));
        } else {
            $this->assign("prescriptions", Prescription::prescriptions_factory($id));
        }

        $this->display(OEGlobalsBag::getInstance()->get('template_dir') . "prescription/" . $this->template_mod . "_fragment.html");
    }

    public function lookup_action()
    {
        $this->assign("FORM_ACTION", OEGlobalsBag::getInstance()->get('webroot') . "/controller.php?" . attr($_SERVER['QUERY_STRING']));
        $this->do_lookup();
        $this->display(OEGlobalsBag::getInstance()->get('template_dir') . "prescription/" . $this->template_mod . "_lookup.html");
    }

    public function edit_action_process()
    {
        if ($_POST['process'] != "true") {
            return;
        }

        //print_r($_POST);

    // Stupid Smarty code treats empty values as not specified values.
    // Since active is a checkbox, represent the unchecked state as -1.
        if (empty($_POST['active'])) {
            $_POST['active'] = '-1';
        }
        if (!empty($_POST['start_date'])) {
            $_POST['start_date'] = DateToYYYYMMDD($_POST['start_date']);
        }

        $this->prescriptions[0] = new Prescription($_POST['id']);
        parent::populate_object($this->prescriptions[0]);
        //echo $this->prescriptions[0]->toString(true);
        $this->prescriptions[0]->persist();
        $_POST['process'] = "";

        $this->assign("GBL_CURRENCY_SYMBOL", OEGlobalsBag::getInstance()->getString('gbl_currency_symbol'));

    // Set the AMC reporting flag (to record percentage of prescriptions that
    // are set as e-prescriptions)
        if (!(empty($_POST['escribe_flag']))) {
              // add the e-prescribe flag
              processAmcCall('e_prescribe_amc', true, 'add', $this->prescriptions[0]->get_patient_id(), 'prescriptions', $this->prescriptions[0]->id);
        } else {
              // remove the e-prescribe flag
              processAmcCall('e_prescribe_amc', true, 'remove', $this->prescriptions[0]->get_patient_id(), 'prescriptions', $this->prescriptions[0]->id);
        }

    // Set the AMC reporting flag (to record prescriptions that checked drug formulary)
        if (!(empty($_POST['checked_formulary_flag']))) {
              // add the e-prescribe flag
              processAmcCall('e_prescribe_chk_formulary_amc', true, 'add', $this->prescriptions[0]->get_patient_id(), 'prescriptions', $this->prescriptions[0]->id);
        } else {
              // remove the e-prescribe flag
              processAmcCall('e_prescribe_chk_formulary_amc', true, 'remove', $this->prescriptions[0]->get_patient_id(), 'prescriptions', $this->prescriptions[0]->id);
        }

    // Set the AMC reporting flag (to record prescriptions that are controlled substances)
        if (!(empty($_POST['controlled_substance_flag']))) {
              // add the e-prescribe flag
              processAmcCall('e_prescribe_cont_subst_amc', true, 'add', $this->prescriptions[0]->get_patient_id(), 'prescriptions', $this->prescriptions[0]->id);
        } else {
              // remove the e-prescribe flag
              processAmcCall('e_prescribe_cont_subst_amc', true, 'remove', $this->prescriptions[0]->get_patient_id(), 'prescriptions', $this->prescriptions[0]->id);
        }

        // Handle dispense after save if requested (Save and Dispense workflow)
        if (!empty($_POST['dispense_after_save']) && $_POST['dispense_after_save'] === '1') {
            $this->dispenseAfterSave();
            return;
        }

        // Handle print after save if requested (Save and Print workflow)
        if (!empty($_POST['print_after_save']) && $_POST['print_after_save'] === '1') {
            $this->printAfterSave();
            return;
        }

        $this->list_action($this->prescriptions[0]->get_patient_id());
        exit;
    }

    /**
     * Dispense drug immediately after saving a new prescription.
     * Uses DrugSalesService for proper inventory management.
     */
    private function dispenseAfterSave(): void
    {
        $prescription = $this->prescriptions[0];
        $drugId = (int)($_POST['dispense_drug_id'] ?? $_POST['drug_id'] ?? 0);
        $quantity = (float)($_POST['disp_quantity'] ?? 0);
        $fee = (float)($_POST['disp_fee'] ?? 0);
        $encounterId = (int)($_POST['dispense_encounter_id'] ?? 0);
        $patientId = $prescription->get_patient_id();
        $prescriptionId = $prescription->id;

        $dispenseError = null;

        if ($drugId <= 0) {
            $dispenseError = xl('No in-house drug selected for dispensing');
        } elseif ($quantity <= 0) {
            $dispenseError = xl('Invalid dispense quantity');
        } elseif ($encounterId <= 0) {
            $dispenseError = xl('No encounter selected for dispensing');
        } else {
            try {
                $drugSalesService = new DrugSalesService();
                $saleId = $drugSalesService->sellDrug(
                    $drugId,
                    $quantity,
                    $fee,
                    $patientId,
                    $encounterId,
                    $prescriptionId
                );

                if (!$saleId) {
                    $dispenseError = xl('Inventory is not available for this order');
                }
            } catch (\Throwable $e) {
                $dispenseError = $e->getMessage();
            }
        }

        if ($dispenseError) {
            // Show error and return to prescription list
            echo "<script>alert(" . js_escape($dispenseError) . "); ";
            echo "window.location.href = 'controller.php?prescription&list&id=" . attr_url($patientId) . "';</script>";
            exit;
        }

        // Success - redirect to prescription list
        $this->list_action($patientId);
        exit;
    }

    /**
     * Print/download PDF immediately after saving a prescription.
     * Redirects to the prescription list with a flag to trigger the print dialog on load.
     * This keeps the dialog open (unlike directly streaming the PDF which would replace the page).
     */
    private function printAfterSave(): void
    {
        $prescriptionId = $this->prescriptions[0]->id;
        $patientId = $this->prescriptions[0]->get_patient_id();
        $this->list_action($patientId, "", $prescriptionId);
        exit;
    }

    public function multiprintfax_header(&$pdf, $p)
    {
        return $this->multiprint_header($pdf, $p);
    }

    public function multiprint_header(&$pdf, $p)
    {
        $this->providerid = $p->provider->id;
        //print header
        $pdf->ezImage(OEGlobalsBag::getInstance()->get('oer_config')['prescriptions']['logo'], null, '50', '', 'center', '');
        $pdf->ezColumnsStart(['num' => 2, 'gap' => 10]);
        $res = sqlQuery(
            "SELECT f.name, f.street, f.city, f.state, f.postal_code, f.phone, f.fax"
            . " FROM users JOIN facility AS f ON f.name = users.facility WHERE users.id = ?",
            [$p->provider->id]
        );
        $addr = '';
        if ($res) {
            $name = (string) ($res['name'] ?? '');
            $street = (string) ($res['street'] ?? '');
            $city = (string) ($res['city'] ?? '');
            $state = (string) ($res['state'] ?? '');
            $zip = (string) ($res['postal_code'] ?? '');
            $phone = (string) ($res['phone'] ?? '');
            $fax = (string) ($res['fax'] ?? '');
            $addr = "<b>{$name}</b>\n{$street}\n{$city}, {$state} {$zip}\nTel:{$phone}"
                . ($fax !== '' ? "\nFax: {$fax}" : '');
        }
        $pdf->ezText($addr, 12);
        $my_y = $pdf->y;
        $pdf->ezNewPage();
        $pdf->ezText('<b>' . $p->provider->get_name_display() . '</b>', 12);
    // A client had a bad experience with a patient misusing a DEA number, so
    // now the doctors write those in on printed prescriptions and only when
    // necessary.  If you need to change this back, then please make it a
    // configurable option.  Faxed prescriptions were not changed.  -- Rod
    // Now it is configurable. Change value in
    //     Administration->Globals->Rx
        if (OEGlobalsBag::getInstance()->getBoolean('rx_enable_DEA')) {
            if ($this->is_faxing || OEGlobalsBag::getInstance()->getBoolean('rx_show_DEA')) {
                $pdf->ezText('<b>' . xl('DEA') . ':</b>' . $p->provider->federal_drug_id, 12);
            } else {
                $pdf->ezText('<b>' . xl('DEA') . ':</b> ________________________', 12);
            }
        }

        if (OEGlobalsBag::getInstance()->getBoolean('rx_enable_NPI')) {
            if ($this->is_faxing || OEGlobalsBag::getInstance()->getBoolean('rx_show_NPI')) {
                    $pdf->ezText('<b>' . xl('NPI') . ':</b>' . $p->provider->npi, 12);
            } else {
                $pdf->ezText('<b>' . xl('NPI') . ':</b> _________________________', 12);
            }
        }

        if (OEGlobalsBag::getInstance()->getBoolean('rx_enable_SLN')) {
            if ($this->is_faxing || OEGlobalsBag::getInstance()->getBoolean('rx_show_SLN')) {
                $pdf->ezText('<b>' . xl('State Lic. #') . ':</b>' . $p->provider->state_license_number, 12);
            } else {
                $pdf->ezText('<b>' . xl('State Lic. #') . ':</b> ___________________', 12);
            }
        }

        $pdf->ezColumnsStop();
        if ($my_y < $pdf->y) {
            $pdf->ezSetY($my_y);
        }

        $pdf->ezText('', 10);
        $pdf->setLineStyle(1);
        $pdf->ezColumnsStart(['num' => 2]);
        $pdf->line($pdf->ez['leftMargin'], $pdf->y, $pdf->ez['pageWidth'] - $pdf->ez['rightMargin'], $pdf->y);
        $pdf->ezText('<b>' . xl('Patient Name & Address') . '</b>', 6);
        $pdf->ezText($p->patient->get_name_display(), 10);
        $res = sqlQuery(
            "SELECT street, city, state, postal_code, phone_home, phone_cell, phone_biz"
            . " FROM patient_data WHERE pid = ?",
            [$p->patient->id]
        );
        $patientAddr = '';
        if ($res) {
            $phone = (string) ($res['phone_home'] ?: ($res['phone_cell'] ?: ($res['phone_biz'] ?: '')));
            $street = (string) ($res['street'] ?? '');
            $city = (string) ($res['city'] ?? '');
            $state = (string) ($res['state'] ?? '');
            $zip = (string) ($res['postal_code'] ?? '');
            $patientAddr = "{$street}\n{$city}, {$state} {$zip}\n{$phone}";
        }
        $pdf->ezText($patientAddr);
        $my_y = $pdf->y;
        $pdf->ezNewPage();
        $pdf->line($pdf->ez['leftMargin'], $pdf->y, $pdf->ez['pageWidth'] - $pdf->ez['rightMargin'], $pdf->y);
        $pdf->ezText('<b>' . xl('Date of Birth') . '</b>', 6);
        $pdf->ezText($p->patient->date_of_birth, 10);
        $pdf->ezText('');
        $pdf->line($pdf->ez['leftMargin'], $pdf->y, $pdf->ez['pageWidth'] - $pdf->ez['rightMargin'], $pdf->y);
        $pdf->ezText('<b>' . xl('Medical Record #') . '</b>', 6);
        $pdf->ezText(str_pad((string) $p->patient->get_pubpid(), 10, "0", STR_PAD_LEFT), 10);
        $pdf->ezColumnsStop();
        if ($my_y < $pdf->y) {
            $pdf->ezSetY($my_y);
        }

        $pdf->ezText('');
        $pdf->line($pdf->ez['leftMargin'], $pdf->y, $pdf->ez['pageWidth'] - $pdf->ez['rightMargin'], $pdf->y);
        $pdf->ezText('<b>' . xl('Prescriptions') . '</b>', 6);
        $pdf->ezText('', 10);
    }

    public function multiprintcss_header($p)
    {
        echo("<div class='paddingdiv'>\n");
        $this->providerid = $p->provider->id;
        echo ("<table cellspacing='0' cellpadding='0' width='100%'>\n");
        echo ("<tr>\n");
        echo ("<td></td>\n");
        echo ("<td>\n");
        echo ("<img WIDTH='68pt' src='./interface/pic/" . OEGlobalsBag::getInstance()->get('oer_config')['prescriptions']['logo_pic'] . "' />");
        echo ("</td>\n");
        echo ("</tr>\n");
        echo ("<tr>\n");
        echo ("<td>\n");
        $res = sqlQuery(
            "SELECT f.name, f.street, f.city, f.state, f.postal_code, f.phone, f.fax"
            . " FROM users JOIN facility AS f ON f.name = users.facility WHERE users.id = ?",
            [$p->provider->id]
        );
        $facilityAddr = '';
        if ($res) {
            $name = (string) ($res['name'] ?? '');
            $street = (string) ($res['street'] ?? '');
            $city = (string) ($res['city'] ?? '');
            $state = (string) ($res['state'] ?? '');
            $zip = (string) ($res['postal_code'] ?? '');
            $phone = (string) ($res['phone'] ?? '');
            $fax = (string) ($res['fax'] ?? '');
            $facilityAddr = '<b>' . text($name) . "</b><br />"
                . text($street) . "<br />"
                . text($city) . ', ' . text($state) . ' ' . text($zip) . "<br />"
                . xl('Tel') . ':' . text($phone)
                . ($fax !== '' ? '<br />' . xl('Fax') . ': ' . text($fax) : '');
        }

        echo ('<span class="large">' . $facilityAddr . '</span>');
        echo ("</td>\n");
        echo ("<td>\n");
        $providerName = $p->provider->get_name_display();
        echo ('<b><span class="large">' . text(is_string($providerName) ? $providerName : '') . '</span></b>' . '<br />');

        if (OEGlobalsBag::getInstance()->getBoolean('rx_enable_DEA')) {
            if (OEGlobalsBag::getInstance()->getBoolean('rx_show_DEA')) {
                $providerDea = $p->provider->federal_drug_id ?? null;
                echo ('<span class="large"><b>' . xl('DEA') . ':</b>' . text(is_string($providerDea) ? $providerDea : '') . '</span><br />');
            } else {
                echo ('<b><span class="large">' . xl('DEA') . ':</span></b> ________________________<br />' );
            }
        }

        if (OEGlobalsBag::getInstance()->getBoolean('rx_enable_NPI')) {
            if (OEGlobalsBag::getInstance()->getBoolean('rx_show_NPI')) {
                $providerNpi = $p->provider->npi ?? null;
                echo ('<span class="large"><b>' . xl('NPI') . ':</b>' . text(is_string($providerNpi) ? $providerNpi : '') . '</span><br />');
            } else {
                echo ('<b><span class="large">' . xl('NPI') . ':</span></b> ________________________<br />');
            }
        }

        if (OEGlobalsBag::getInstance()->getBoolean('rx_enable_SLN')) {
            if (OEGlobalsBag::getInstance()->getBoolean('rx_show_SLN')) {
                $providerSln = $p->provider->state_license_number ?? null;
                echo ('<span class="large"><b>' . xl('State Lic. #') . ':</b>' . text(is_string($providerSln) ? $providerSln : '') . '</span><br />');
            } else {
                echo ('<b><span class="large">' . xl('State Lic. #') . ':</span></b> ________________________<br />');
            }
        }

        echo ("</td>\n");
        echo ("</tr>\n");
        echo ("<tr>\n");
        echo ("<td rowspan='2' class='bordered'>\n");
        echo ('<b><span class="small">' . xl('Patient Name & Address') . '</span></b>' . '<br />');
        echo (text($p->patient->get_name_display()) . '<br />');
        $res = sqlQuery(
            "SELECT street, city, state, postal_code, phone_home, phone_cell, phone_biz"
            . " FROM patient_data WHERE pid = ?",
            [$p->patient->id]
        );
        if ($res) {
            $phone = (string) ($res['phone_home'] ?: ($res['phone_cell'] ?: ($res['phone_biz'] ?: '')));
            $street = (string) ($res['street'] ?? '');
            $city = (string) ($res['city'] ?? '');
            $state = (string) ($res['state'] ?? '');
            $zip = (string) ($res['postal_code'] ?? '');
            echo text($street) . '<br />'
                . text($city) . ', ' . text($state) . ' ' . text($zip) . '<br />'
                . text($phone);
        }
        echo ("</td>\n");
        echo ("<td class='bordered'>\n");
        echo ('<b><span class="small">' . xl('Date of Birth') . '</span></b>' . '<br />');
        $patientDob = $p->patient->date_of_birth ?? null;
        echo (text(is_string($patientDob) ? $patientDob : ''));
        echo ("</td>\n");
        echo ("</tr>\n");
        echo ("<tr>\n");
        echo ("<td class='bordered'>\n");
        echo ('<b><span class="small">' . xl('Medical Record #') . '</span></b>' . '<br />');
        echo text(str_pad((string) $p->patient->get_pubpid(), 10, "0", STR_PAD_LEFT));
        echo ("</td>\n");
        echo ("</tr>\n");
        echo ("<tr>\n");
        echo ("<td colspan='2' class='bordered'>\n");
        echo ('<b><span class="small">' . xl('Prescriptions') . '</span></b>');
        echo ("</td>\n");
        echo ("</tr>\n");
        echo ("</table>\n");
    }

    public function multiprintcss_preheader()
    {
        // this sets styling and other header information of the multiprint css sheet
        echo ("<html>\n");
        echo ("<head>\n");
        echo ("<style>\n");
        echo ("div {\n");
        echo (" padding: 0;\n");
        echo (" margin: 0;\n");
        echo ("}\n");
        echo ("body {\n");
        echo (" font-family: sans-serif;\n");
        echo (" font-weight: normal;\n");
        echo (" font-size: 10pt;\n");
        echo (" background: white;\n");
        echo (" color: black;\n");
        echo ("}\n");
        echo ("span.large {\n");
        echo (" font-size: 12pt;\n");
        echo ("}\n");
        echo ("span.small {\n");
        echo (" font-size: 6pt;\n");
        echo ("}\n");
        echo ("td {\n");
        echo (" vertical-align: top;\n");
        echo (" width: 50%;\n");
        echo (" font-size: 10pt;\n");
        echo (" padding-bottom: 8pt;\n");
        echo ("}\n");
        echo ("td.bordered {\n");
        echo (" border-top:1pt solid black;\n");
        echo ("}\n");
        echo ("div.paddingdiv {\n");
        echo (" width: 524pt;\n");
        echo (" height: 668pt;\n");
        echo ("}\n");
        echo ("div.scriptdiv {\n");
        echo (" padding-top: 12pt;\n");
        echo (" padding-bottom: 22pt;\n");
        echo (" padding-left: 35pt;\n");
        echo (" border-bottom:1pt solid black;\n");
        echo ("}\n");
        echo ("div.signdiv {\n");
        echo (" margin-top: 40pt;\n");
        echo (" font-size: 12pt;\n");
        echo ("}\n");
        echo ("</style>\n");

        echo ("<title>" . xlt('Prescription') . "</title>\n");
        echo ("</head>\n");
        echo ("<body>\n");
    }

    public function multiprintfax_footer(&$pdf)
    {
        return $this->multiprint_footer($pdf);
    }

    public function current_user_has_signature(): bool
    {
        if (!empty($this->pconfig['signature'])) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $sigfile = str_replace('{userid}', $session->get("authUser"), $this->pconfig['signature']);
            if (file_exists($sigfile)) {
                return true;
            }
        }
        return false;
    }

    public function multiprint_footer(&$pdf)
    {
        if (
            $this->pconfig['use_signature']
            && $this->current_user_has_signature()
            && ( $this->is_faxing || $this->is_print_to_fax )
        ) {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $sigfile = str_replace('{userid}', $session->get('authUser'), $this->pconfig['signature']);
            if (file_exists($sigfile)) {
                $pdf->ezText(xl('Signature') . ": ", 12);
                $width = 0; // set to 0 so it uses the image width
                $pdf->ezImage($sigfile, null, 0, "none", "center");
                $pdf->ezText(xl('Date') . ": " . date(DateFormatterUtils::getShortDateFormat()), 12);
                if ($this->is_print_to_fax) {
                    $pdf->ezText(xl('Please do not accept this prescription unless it was received via facsimile.'));
                }

                $addenumFile = $this->pconfig['addendum_file'];
                if (file_exists($addenumFile)) {
                    $pdf->ezText('');
                    $f = fopen($addenumFile, "r");
                    while (($line = fgets($f)) !== false) {
                        $pdf->ezText(rtrim($line));
                    }
                }

                return;
            }
        }

        $pdf->ezText("\n\n\n\n" . xl('Signature') . ":________________________________\n" . xl('Date') . ": " . date(DateFormatterUtils::getShortDateFormat()), 12);
    }

    public function multiprintcss_footer()
    {
        echo ("<div class='signdiv'>\n");
        echo (xlt('Signature') . ":________________________________<br />");
        echo (xlt('Date') . ": " . text(date(DateFormatterUtils::getShortDateFormat())));
        echo ("</div>\n");
        echo ("</div>\n");
    }

    public function multiprintcss_postfooter()
    {
        echo("<script>\n");
        echo("opener.top.printLogPrint(window);\n");
        echo("</script>\n");
        echo("</body>\n");
        echo("</html>\n");
    }

    public function get_prescription_body_text($p): string
    {
        $body = '<b>' . xlt('Rx') . ': ' . text($p->get_drug()) . ' ' . text($p->get_size()) . ' ' . text($p->get_unit_display());
        if ($p->get_form()) {
            $body .= ' [' . text($p->form_array[$p->get_form()]) . "]";
        }

        $body .= "</b>     <i>" .
            text($p->substitute_array[$p->get_substitute()]) . "</i>\n" .
            '<b>' . xlt('Disp #') . ':</b> <u>' . text($p->get_quantity()) . "</u>\n" .
            '<b>' . xlt('Sig') . ':</b> ' . text($p->get_dosage() ?? '') . ' ' . text($p->form_array[$p->get_form()] ?? '') . ' ' .
            text($p->route_array[$p->get_route()] ?? '') . ' ' . text($p->interval_array[$p->get_interval()] ?? '') . "\n";
        if ($p->get_refills() > 0) {
            $body .= "\n<b>" . xlt('Refills') . ":</b> <u>" .  text($p->get_refills());
            if ($p->get_per_refill()) {
                $body .= " " . xlt('of quantity') . " " . text($p->get_per_refill());
            }

            $body .= "</u>\n";
        } else {
            $body .= "\n<b>" . xlt('Refills') . ":</b> <u>0 (" . xlt('Zero') . ")</u>\n";
        }

        $note = $p->get_note();
        if ($note != '') {
            $body .= "\n" . text($note) . "\n";
        }

        return $body;
    }

    public function multiprintfax_body(&$pdf, $p)
    {
        return $this->multiprint_body($pdf, $p);
    }

    public function multiprint_body(&$pdf, $p)
    {
        $pdf->ez['leftMargin'] += $pdf->ez['leftMargin'];
        $pdf->ez['rightMargin'] += $pdf->ez['rightMargin'];
        $d = $this->get_prescription_body_text($p);
        if ($pdf->ezText($d, 10, [], 1)) {
            $pdf->ez['leftMargin'] -= $pdf->ez['leftMargin'];
            $pdf->ez['rightMargin'] -= $pdf->ez['rightMargin'];
            $this->multiprint_footer($pdf);
            $pdf->ezNewPage();
            $this->multiprint_header($pdf, $p);
            $pdf->ez['leftMargin'] += $pdf->ez['leftMargin'];
            $pdf->ez['rightMargin'] += $pdf->ez['rightMargin'];
        }

        $my_y = $pdf->y;
        $pdf->ezText($d, 10);
        if ($this->pconfig['shading']) {
            $pdf->setColor(.9, .9, .9);
            $pdf->filledRectangle($pdf->ez['leftMargin'], $pdf->y, $pdf->ez['pageWidth'] - $pdf->ez['rightMargin'] - $pdf->ez['leftMargin'], $my_y - $pdf->y);
            $pdf->setColor(0, 0, 0);
        }

        $pdf->ezSetY($my_y);
        $pdf->ezText($d, 10);
        $pdf->ez['leftMargin'] = OEGlobalsBag::getInstance()->getInt('rx_left_margin');
        $pdf->ez['rightMargin'] = OEGlobalsBag::getInstance()->getInt('rx_right_margin');
        $pdf->ezText('');
        /** @var int $pageWidth */
        $pageWidth = $pdf->ez['pageWidth'];
        $pdf->line($pdf->ez['leftMargin'], $pdf->y, $pageWidth - $pdf->ez['rightMargin'], $pdf->y);
        $pdf->ezText('');
    }

    public function multiprintcss_body($p)
    {
        $d = $this->get_prescription_body_text($p);
        $patterns =  ['/\n/','/     /'];
        $replace =  ['<br />','&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;'];
        $d = preg_replace($patterns, $replace, $d);
        echo ("<div class='scriptdiv'>\n" . $d . "</div>\n");
    }

    public function multiprintfax_action($id = "")
    {
        $this->is_print_to_fax = true;
        return $this->multiprint_action($id);
    }

    public function multiprint_action($id = "")
    {
        $_POST['process'] = "true";
        if (empty($id)) {
            $this->function_argument_error();
        }

        [$pdf, $patient] = $this->generatePdfObjectForPrescriptionIds($id);

        $pFirstName = $patient->fname; //modified by epsdky for prescription filename change to include patient name and ID
        $pFName = convert_safe_file_dir_name($pFirstName);
        $modedFileName = "Rx_{$pFName}_{$patient->id}.pdf";
        $pdf->ezStream(['Content-Disposition' => $modedFileName]);
        return;
    }

    public function multiprintplain_header($p)
    {
        $this->providerid = $p->provider->id;
        $sql = "SELECT f.name, f.street, f.state, f.postal_code, f.phone, if(f.fax != '', f.fax, '') FROM users JOIN facility AS f ON f.name = users.facility where users.id = ?";
        $result = QueryUtils::fetchRecords($sql, [$p->provider->id]);
        $address = '';
        if (!empty($result)) {
            $res = $result[0];
            $parts = [];
            $parts[] = $res['name'];
            $parts[] = $res['street'];
            if (!empty($res['city'])) {
                $parts[] = $res['city'] ?? '' . ', ' . $res['state'] ?? '' . ' ' . $res['postal_code'] ?? '';
            } elseif (!empty($res['state']) && !empty($res['postal_code'])) {
                $parts[] = $res['state'] ?? '' . ' ' . $res['postal_code'] ?? '';
            }
            if (!empty($res['phone'])) {
                $parts[] = xl('Tel:') . $res['phone'] ?? '';
            }
            if (!empty($res['fax'])) {
                $parts[] = xl('Fax:') . $res['fax'] ?? '';
            }
            $address = implode("\n", $parts);
            if (trim($address) == "") {
                $address = "";
            }
        }
        echo xl("Digital Prescription Information") . "\n";
        echo xl("Prescriber") . "\n";
        echo $address;
        echo ("\n");
        echo ("\n");
        echo ($p->provider->get_name_display()) . "\n";

        if (OEGlobalsBag::getInstance()->getBoolean('rx_enable_DEA')) {
            if (OEGlobalsBag::getInstance()->getBoolean('rx_show_DEA')) {
                echo (xl('DEA') . ':' . $p->provider->federal_drug_id . "\n");
            } else {
                echo (xl('DEA') . ": ________________________\n" );
            }
        }

        if (OEGlobalsBag::getInstance()->getBoolean('rx_enable_NPI')) {
            if (OEGlobalsBag::getInstance()->getBoolean('rx_show_NPI')) {
                echo (xl('NPI') . ':' . $p->provider->npi . '') . "\n";
            } else {
                echo ('' . xl('NPI') . ": ________________________\n");
            }
        }

        if (OEGlobalsBag::getInstance()->getBoolean('rx_enable_SLN')) {
            if (OEGlobalsBag::getInstance()->getBoolean('rx_show_SLN')) {
                echo (xl('State Lic. #') . ':' . $p->provider->state_license_number . "\n");
            } else {
                echo (xl('State Lic. #') . ": ________________________\n");
            }
        }
        echo "\n\n";
        echo (xl('Patient Name & Address') . "\n");
        echo ($p->patient->get_name_display() . "\n");
        $sql = "SELECT street, city, `state`, postal_code, if(phone_home!='',phone_home,if(phone_cell!='',phone_cell,if(phone_biz!='',phone_biz,''))) AS phone from patient_data where pid = ?";
        $result = QueryUtils::fetchRecords($sql, [$p->patient->id]);
        $address = '';
        if (!empty($result)) {
            $res = $result[0];
            $parts = [];
            $parts[] = $res['street'];
            if (!empty($res['city'])) {
                $parts[] = $res['city'] ?? '' . ', ' . $res['state'] ?? '' . ' ' . $res['postal_code'] ?? '';
            } elseif (!empty($res['state']) && !empty($res['postal_code'])) {
                $parts[] = $res['state'] ?? '' . ' ' . $res['postal_code'] ?? '';
            }

            if (!empty($res['phone'])) {
                $parts[] = xl('Tel:') . $res['phone'] ?? '';
            }
            $address = implode("\n", $parts);
            $address = trim($address);
        }

        echo $address;
        echo "\n";
        echo xl('Date of Birth') . " ";
        echo $p->patient->date_of_birth;
        echo "\n";
        echo xl('Medical Record #');
        echo str_pad((string) $p->patient->get_pubpid(), 10, "0", STR_PAD_LEFT);
        echo "\n\n";
        echo xl('Prescriptions') . "\n";
    }


    public function multiprintplain_footer()
    {
        echo xl('Signature') . ":________________________________\n";
        echo xl('Date') . ": " . date(DateFormatterUtils::getShortDateFormat()) . "\n";
    }


    /**
     * Outputs a JSON response of the subject and message body for the prescription contents to go into a native
     * email client.  Useful if you want to use the native mailto: handler in the browser or user-agent's operating system.
     * @return void
     */
    public function getDefaultMailClientText_action()
    {
        $idsGet = filter_input(INPUT_GET, 'ids');

        if (empty($idsGet)) {
            $this->function_argument_error();
            return;
        }
        ob_start();

        $ids = preg_split('/::/', substr((string) $idsGet, 1, strlen((string) $idsGet) - 2), -1, PREG_SPLIT_NO_EMPTY);

        $on_this_page = 0;
        foreach ($ids as $id) {
            $p = new Prescription($id);
            if ($on_this_page == 0) {
                $this->multiprintplain_header($p);
            }

            if (++$on_this_page > 3 || $p->provider->id != $this->providerid) {
                $this->multiprintplain_footer();
                $this->multiprintplain_header($p);
                $on_this_page = 1;
            }

            // we don't want any html in the plain text rendering
            echo strip_tags($this->get_prescription_body_text($p));
        }

        $this->multiprintplain_footer();
        $data = ob_get_clean();
        $result = [
            'subject' => OEGlobalsBag::getInstance()->getString('openemr_name') . " " . xl(" Prescription ")
            ,'message' => $data
        ];
        http_response_code(200);
        header("Content-Type:" . "application/json");
        echo json_encode($result);
        return;
    }

    public function multiprintcss_action($id = "")
    {
        $_POST['process'] = "true";
        if (empty($id)) {
            $this->function_argument_error();
        }

        $this->multiprintcss_preheader();

        $this->_state = false; // Added by Rod - see Controller.class.php
        $ids = preg_split('/::/', substr((string) $id, 1, strlen((string) $id) - 2), -1, PREG_SPLIT_NO_EMPTY);

        $on_this_page = 0;
        foreach ($ids as $id) {
            $p = new Prescription($id);
            if ($on_this_page == 0) {
                $this->multiprintcss_header($p);
            }

            if (++$on_this_page > 3 || $p->provider->id != $this->providerid) {
                $this->multiprintcss_footer();
                $this->multiprintcss_header($p);
                $on_this_page = 1;
            }

            $this->multiprintcss_body($p);
        }

        $this->multiprintcss_footer();
        $this->multiprintcss_postfooter();
        return;
    }

    public function send_action_process()
    {
        $dummy = ""; // Added by Rod to avoid run-time warnings
        if ($_POST['process'] != "true") {
            return;
        }
        $id = $_POST['sendEmailPrescriptionIds'];

        if (empty($id)) {
            $this->function_argument_error();
        }
        $sendAsPDF = intval($_POST['sendAsPdf'] ?? 0) == 1;

        $patient = $this->email_prescription($id, $_POST['email_to'], $sendAsPDF);
        return $this->list_action($patient->id);
    }

    public function print_prescription($p, &$toFile)
    {
        $pdf = new Cezpdf(OEGlobalsBag::getInstance()->get('rx_paper_size'));
        $pdf->ezSetMargins(OEGlobalsBag::getInstance()->getInt('rx_top_margin'), OEGlobalsBag::getInstance()->getInt('rx_bottom_margin'), OEGlobalsBag::getInstance()->getInt('rx_left_margin'), OEGlobalsBag::getInstance()->getInt('rx_right_margin'));

        $pdf->selectFont('Helvetica');

        // Signature images are to be used only when faxing.
        if (!empty($toFile)) {
            $this->is_faxing = true;
        }

        $this->multiprint_header($pdf, $p);
        $this->multiprint_body($pdf, $p);
        $this->multiprint_footer($pdf);

        if (!empty($toFile)) {
            $toFile = $pdf->ezOutput();
        } else {
            $pdf->ezStream();
            // $pdf->ezStream(array('compress' => 0)); // for testing with uncompressed output
        }

        return;
    }

    public function print_prescription_css($p, &$toFile)
    {

        $this->multiprintcss_preheader();
        $this->multiprintcss_header($p);
        $this->multiprintcss_body($p);
        $this->multiprintcss_footer();
        $this->multiprintcss_postfooter();
    }

    public function email_prescription($id, $email, $sendAsPdf)
    {
        if (empty($email)) {
            $this->assign("process_result", "Email could not be sent, the address supplied: '$email' was empty or invalid.");
            return;
        }

        $mail = new MyMailer();
        if ($sendAsPdf) {
            [$pdf, $patient] = $this->generatePdfObjectForPrescriptionIds($id);
            $pdfAsString = $pdf->output();
            $mailBody = OEGlobalsBag::getInstance()->getString('openemr_name') . " " . xl("Prescription attached to this email.") . " " . xl("Patient") . " " . $patient->get_name_display();
        } else {
            [$mailBody, $patient] = $this->generateHtmlObjectForPrescriptionIds($id);
            $mail->isHTML(true);
        }

        $mail->From = OEGlobalsBag::getInstance()->getString('practice_return_email_path');
//        $mail->FromName = $p->provider->get_name_display();
//        $text_body  = $p->get_prescription_display();
        $mail->Body = $mailBody;
        $mail->Subject = OEGlobalsBag::getInstance()->getString('openemr_name') . " " . xl("Prescription");
        $mail->AddAddress($email);
        if ($sendAsPdf) {
            $mail->addStringAttachment($pdfAsString, 'Prescription-' . date("Y-m-d_H_i_s") . ".pdf");
        }

        if ($mail->Send()) {
            $this->assign("process_result", "Email was successfully sent to: " . $email);
            return $patient;
        } else {
            $this->assign("process_result", "There has been a mail error sending to " . $_POST['email_to'] . " " . $mail->ErrorInfo);
            return $patient;
        }
    }

    public function do_lookup()
    {
        if ($_POST['process'] != "true") {
                    // don't do a lookup
            $this->assign("drug", $_GET['drug']);
                    return;
        }

        // process the lookup
        $this->assign("drug", $_POST['drug']);
        $list = [];
        if (!empty($_POST['drug'])) {
            $list = $this->RxList->getList($_POST['drug']);
        }

        if (is_array($list)) {
            $list = array_flip($list);
            $this->assign("drug_options", $list);
            $this->assign("drug_values", array_keys($list));
        } else {
            $this->assign("NO_RESULTS", xl("No results found for") . ": " . $_POST['drug']);
        }

        //print_r($_POST);
        //$this->assign("PROCESS","");

        $_POST['process'] = "";
    }

    public function fax_prescription($p, $faxNum)
    {
        $err = "Sent fax";
        //strip - ,(, ), and ws
        $faxNum = preg_replace("/(-*)(\(*)(\)*)(\s*)/", "", (string) $faxNum);
        //validate the number

        if (!empty($faxNum) && is_numeric($faxNum)) {
            //get the sendfax command and execute it
            $cmd = $this->pconfig['sendfax'];
            // prepend any prefix to the fax number
            $pref = $this->pconfig['prefix'];
            $faxNum = $pref . $faxNum;
            if (empty($cmd)) {
                $err .= " Send fax not set in includes/config.php";
            } else {
                //generate file to fax
                $faxFile = "Failed";
                $this->print_prescription($p, $faxFile);
                if (empty($faxFile)) {
                    $err .= " print_prescription returned empty file";
                }

                $fileName = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/documents/" . $p->get_id() .
                $p->get_patient_id() . "_fax_.pdf";
                //print "filename is $fileName";
                touch($fileName); // php bug
                $handle = fopen($fileName, "w");
                if (!$handle) {
                    $err .= " Failed to open file $fileName to write fax to";
                }

                if (fwrite($handle, (string) $faxFile) === false) {
                    $err .= " Failed to write data to $fileName";
                }

                fclose($handle);
                $args = " -n -d $faxNum $fileName";
                //print "command is $cmd $args<br />";
                exec($cmd . $args);
            }
        } else {
            $err = "bad fax number passed to function";
        }

        if ($err) {
            $this->assign("process_result", $err);
        }
    }

    private function generatePdfObjectForPrescriptionIds(mixed $id): array
    {
        $pdf = new Cezpdf(OEGlobalsBag::getInstance()->get('rx_paper_size'));
        $pdf->ezSetMargins(OEGlobalsBag::getInstance()->getInt('rx_top_margin'), OEGlobalsBag::getInstance()->getInt('rx_bottom_margin'), OEGlobalsBag::getInstance()->getInt('rx_left_margin'), OEGlobalsBag::getInstance()->getInt('rx_right_margin'));
        $pdf->selectFont('Helvetica');

        // $print_header = true;
        $on_this_page = 0;

        //print prescriptions body
        $this->_state = false; // Added by Rod - see Controller.class.php
        $ids = preg_split('/::/', substr((string) $id, 1, strlen((string) $id) - 2), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($ids as $id) {
            $p = new Prescription($id);
            // if ($print_header == true) {
            if ($on_this_page == 0) {
                $this->multiprint_header($pdf, $p);
            }

            if (++$on_this_page > 3 || $p->provider->id != $this->providerid) {
                $this->multiprint_footer($pdf);
                $pdf->ezNewPage();
                $this->multiprint_header($pdf, $p);
                // $print_header = false;
                $on_this_page = 1;
            }

            $this->multiprint_body($pdf, $p);
        }

        $this->multiprint_footer($pdf);
        return [$pdf, $p->patient];
    }

    private function generateHtmlObjectForPrescriptionIds($id): array
    {
        ob_start();
        $this->multiprintcss_action($id);
        $html = ob_get_clean();
        $ids = preg_split('/::/', substr((string) $id, 1, strlen((string) $id) - 2), -1, PREG_SPLIT_NO_EMPTY);
        if (!empty($ids)) {
            $prescription = new Prescription($ids[0]);
        }
        return [$html, $prescription->patient];
    }

    private function getDiagnosisCodesList(Prescription $prescription): array
    {
        $codeTypesService = $this->getCodeTypesService();
        $listsService = new PatientIssuesService();
        $activeIssues = $listsService->getActiveIssues($prescription->get_patient_id());
        $formattedCodes = [];
        $diagnosis = $prescription->get_diagnosis();
        $selectedCodes = !empty($diagnosis) ? explode(';', $prescription->get_diagnosis() ?? '') : [];
        $selectedCodes = array_combine($selectedCodes, $selectedCodes);
        $formattedCodesByCode = [];
        if ($activeIssues->hasData()) {
            foreach ($activeIssues->getData() as $issue) {
                $codes = $issue['diagnosis'];
                $issueCodes = !empty($codes) ? explode(';', (string) $codes) : [];
                foreach ($issueCodes as $code) {
                    // already exists in the list so we skip over it.
                    if (isset($formattedCodesByCode[$code])) {
                        continue;
                    }
                    $description = $codeTypesService->lookup_code_description($code);
                    $formattedCodes[] = [
                        'value' => $code,
                        'text' => $description . ' (' . $code . ')',
                        'selected' => isset($selectedCodes[$code])
                    ];
                    $formattedCodesByCode[$code] = true;
                    // clear it out so we don't show duplicates
                    if (isset($selectedCodes[$code])) {
                        unset($selectedCodes[$code]);
                    }
                }
            }
        }
        // add any remaining selected codes that were not in active issues, but do exist in the prescription
        foreach ($selectedCodes as $code) {
            $description = $codeTypesService->lookup_code_description($code);
            $formattedCodes[] = [
                'value' => $code,
                'text' => $description . ' (' . $code . ')',
                'selected' => true
            ];
        }
        return $formattedCodes;
    }
}
