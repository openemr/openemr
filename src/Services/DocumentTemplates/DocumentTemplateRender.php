<?php

/**
 * Document Template Rendering class.
 * Originated from download_template.php
 * to substitute directives with html to create a document.
 * Greatly expanded from a core feature by Rod Roark for portal.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 *
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Ruth Moulton
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2013-2014 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2016-2023 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\DocumentTemplates;

use Composer\Pcre\Preg;
use HTMLPurifier;
use HTMLPurifier_Config;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\PhoneNumberService;
use OpenEMR\Services\VersionService;
use Psr\Log\LoggerInterface;
use RuntimeException;

$srcDir = OEGlobalsBag::getInstance()->getSrcDir();
require_once($srcDir . '/appointments.inc.php');
require_once($srcDir . '/options.inc.php');

class DocumentTemplateRender
{
    private $user;
    private int $nextLocation = 0; // offset to resume scanning
    private mixed $keyLocation = false; // offset of a potential {string} to replace
    private int $keyLength = 0; // length of {string} to replace
    private int $groupLevel = 0; // 0 if not in a {GRP} section
    private int $groupCount = 0; // 0 if no items in the group yet
    private string $itemSeparator = '; '; // separator between group items
    private $ptrow = [];
    private $enrow = [];
    private $hisrow = [];
    private ?ClinicalPlaceholders $clinical = null;
    private int $clinicalEncounter = 0;
    private int $inputs_cnt = -1;
    private int $obj_cnt = -1;
    private int $grp_cnt = -1;
    private int $chk_cnt = -1;
    private int $ta_cnt = -1;
    private int $signed_cnt = -1;
    private bool $html_flag = false;
    /** Per-render token prefix for markup held back from the final purify. */
    private string $markupNonce = '';
    /** @var array<string, string> token => markup the renderer built itself */
    private array $markupFragments = [];
    private readonly mixed $encounter;
    public $version;
    private readonly DocumentTemplateService $templateService;
    private readonly ClinicalPlaceholderLoader $clinicalLoader;
    private readonly LoggerInterface $logger;

    /**
     * The constructor $pid is loosely typed for back-compat with callers that
     * pass it as a string or null; this is the narrowed int form used for
     * patient-scoped template lookups.
     */
    private readonly int $pidInt;

    public function __construct(
        private $pid,
        $user,
        $encounter = null,
        ?LoggerInterface $logger = null,
        ?ClinicalPlaceholderLoader $clinicalLoader = null,
    ) {
        $this->pidInt = is_numeric($pid) ? (int) $pid : 0;
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $this->user = $user ?: $session->get('authUserID', 0);
        $this->encounter = $encounter ?: OEGlobalsBag::getInstance()->get('encounter');
        $this->version = (string) (new VersionService())->getSoftwareVersion();
        $this->templateService = new DocumentTemplateService();
        $this->clinicalLoader = $clinicalLoader ?? new ClinicalPlaceholderLoader();
        $this->logger = $logger ?? ServiceContainer::getLogger();
    }

    /**
     * Parse and render template directives.
     */
    public function doRender($template_id, $template_content = null, $json_data = null): string
    {
        $formData = [];
        // Load the clinical values afresh for each render, as the patient row below is.
        $this->clinical = null;
        // Get patient demographic info. pd.ref_providerID
        $this->ptrow = sqlQuery("SELECT pd.*, " . "ur.fname AS ur_fname, ur.mname AS ur_mname, ur.lname AS ur_lname, ur.title AS ur_title, ur.specialty AS ur_specialty " . "FROM patient_data AS pd " . "LEFT JOIN users AS ur ON ur.id = ? " . "WHERE pd.pid = ?", [$this->user, $this->pid]);

        $this->hisrow = sqlQuery("SELECT * FROM history_data WHERE pid = ? " . "ORDER BY date DESC LIMIT 1", [
            $this->pid
        ]);

        $this->enrow = [];
        // Get some info for the currently selected encounter.
        if ($this->encounter) {
            $this->enrow = sqlQuery("SELECT * FROM form_encounter WHERE pid = ? AND " . "encounter = ?", [
                $this->pid,
                $this->encounter
            ]);
        }
        // From database — fetch scoped to the renderer's bound patient.
        if (!empty($template_id)) {
            $row = $this->templateService->fetchTemplateForPatient($template_id, $this->pidInt);
            if (!is_array($row)) {
                throw new RuntimeException(xlt("Template not available for this patient."));
            }
            $template = $row['template_content'];
        } elseif (!empty($template_content)) {
            $template = $template_content;
        } else {
            throw new RuntimeException(xlt("No content to render in template render."));
        }
        if ($json_data) {
            // prepare and include data array from form data by javascript
            // of format [{"name":"","value":"","type":""}] for PHP rendering.
            $jsData = json_decode((string) $json_data, true);
            foreach ($jsData as $e) {
                $formData[$e['name']] = $e['value'] ?? '';
            }
        }
        // test for new style directive replace for legacy.
        $template = str_replace('<style type="text/css">', '{styleBlockStart}', $template);
        $template = str_replace('<style>', '{styleBlockStart}', $template);
        $template = str_replace('</style>', '{styleBlockEnd}', $template);
        // purify html (and remove js)
        $isLegacy = stripos($template, 'portal_version') === false;
        $config = HTMLPurifier_Config::createDefault();
        $purifyTempDir = OEGlobalsBag::getInstance()->getString('temporary_files_dir') . DIRECTORY_SEPARATOR . 'htmlpurifier';
        if (
            !is_dir($purifyTempDir)
        ) {
            if (!mkdir($purifyTempDir, 0700, true)) {
                $this->logger->error("Could not create directory ", [$purifyTempDir]);
            }
        }
        $config->set('Cache.SerializerPath', $purifyTempDir);
        $config->set('Core.Encoding', 'UTF-8');
        $purify = new HTMLPurifier($config);
        $edata = $purify->purify($template);
        // Purify escapes URIs.
        // Add back escaped directive delimiters so any directives in a URL will be parsed by our engine.
        $edata = str_replace('%7B', '{', $edata);
        $edata = str_replace('%7D', '}', $edata);
        // A document with an embedded form keeps the form's ID in its encounter field, so the
        // field names no visit for the clinical values. Check the purified markup, where
        // encoded directive braces have been decoded.
        $this->clinicalEncounter = self::embedsForm($edata) || !is_numeric($this->encounter) ? 0 : (int) $this->encounter;
        // do the substitutions (ie. magic)
        $this->markupNonce = bin2hex(random_bytes(16));
        $this->markupFragments = [];
        $edata = $this->doSubs($edata, $formData);
        // Purify again to check each substituted value where it landed,
        // then put back the form markup the renderer built itself.
        $edata = strtr($purify->purify($edata), $this->markupFragments);
        if (!$isLegacy) {
            // only inserts when a new template is fetched.
            $edata .= "<input id='portal_version' name='portal_version' type='hidden' value='New' />";
        }
        if ($this->html_flag) { // return raw minified html template
            $html = trim(str_replace(["\r\n", "\r", "\n"], '', $edata));
        } else { // add br for lf in text template
            $html = trim(str_replace(["\r\n", "\r", "\n"], '<br />', $edata));
        }

        return $html;
    }

    /**
     * Top level function for scanning and replacement of a file's contents.
     *
     * @param array<mixed> $formData
     */
    private function doSubs(string $s, array $formData): string
    {
        $this->nextLocation = 0;
        $this->groupLevel = 0;
        $this->groupCount = 0;

        while (($this->keyLocation = strpos($s, '{', $this->nextLocation)) !== false) {
            $this->nextLocation = $this->keyLocation + 1;

            if ($this->keySearch($s, '{PatientSignature}')) {
                $sigfld = '<script>page.presentPatientSignature=true;</script>';
                $sigfld .= '<img class="signature m-1" name="patient_signature' . ++$this->signed_cnt . '" id="patientSignature" style="background-color: white;cursor:pointer;color: red;vertical-align: middle;max-height: 65px;height: 65px !important;width: auto !important;" data-type="patient-signature" data-action="fetch_signature" alt="' . xla("Click in signature") . '" data-pid="' . attr((int)$this->pid) . '" data-user="' . attr($this->user) . '" src="' . attr($formData['patient_signature' . $this->signed_cnt] ?? '') . '" />';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{AdminSignature}')) {
                $sigfld = '<script>page.presentAdminSignature=true;</script>';
                $sigfld .= '<img class="signature m-1" name="admin_signature' . ++$this->signed_cnt . '" id="adminSignature" style="background-color: white;cursor:pointer;color: red;vertical-align: middle;max-height: 65px;height: 65px !important;width: auto !important;" data-type="admin-signature" data-action="fetch_signature" alt="' . xla("Click in signature") . '" data-pid="' . attr((int)$this->pid) . '" data-user="' . attr($this->user) . '" src="' . attr($formData['admin_signature' . $this->signed_cnt] ?? '') . '" />';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{WitnessSignature}')) {
                $sigfld = '<script>page.presentWitnessSignature=true;</script>';
                $sigfld .= '<img class="signature m-1" name="witness_signature' . ++$this->signed_cnt . '" id="witnessSignature" style="background-color: white;cursor:pointer;color: red;vertical-align: middle;max-height: 65px;height: 65px !important;width: auto !important;" data-type="witness-signature" data-action="fetch_signature" alt="' . xla("Click in signature") . '" data-pid="' . attr((int)$this->pid) . '" data-user="' . attr($this->user) . '" src="' . attr($formData['witness_signature' . $this->signed_cnt] ?? '') . '" />';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{SignaturesRequired}')) {
                $sigfld = '<script>page.signaturesRequired=true;var signMsg=' . xlj("A signature is required for this document. Please sign document where required") . ';</script>' . "\n";
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif (preg_match('/^{(Questionnaire):(.*)}/', substr($s, $this->keyLocation), $matches)) {
                $q_id = $matches[2];
                $this->keyLength = strlen($matches[0]);
                $src = $formData['encounterForm'] ?? '';
                $sigfld = "<script>page.isFrameForm=1;page.isQuestionnaire=1;page.encounterFormName=" . js_escape($q_id) . "</script>";
                $sigfld .= "<iframe id='encounterForm' class='questionnaires' style='height:100vh;width:100%;border:0;' src='" . attr($this->sanitizeIframeSrc($src)) . "'></iframe>";
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif (preg_match('/^{(QuestionnaireURLLoinc)\|(.*)\|(.*)\|(.*)}/', substr($s, $this->keyLocation), $matches)) {
                // deprecated 09/23/2022 Unsure this directive is useful!
                $q_url = $matches[3];
                $form_id = $matches[4];
                $form_name = $matches[2];
                $this->keyLength = strlen($matches[0]);
                $src = './../questionnaire_template.php?isPortal=1&type=loinc_form&name=' . urlencode($form_name) . '&url=' . urlencode($q_url) . '&form_code=' . urlencode($form_id);
                $sigfld = "<script>page.isFrameForm=1;page.isQuestionnaire=1;page.encounterFormName=" . js_escape($form_name) . "</script>";
                $sigfld .= "<iframe id='encounterForm' class='questionnaires' style='height:100vh;width:100%;border:0;' src='" . attr($this->sanitizeIframeSrc($src)) . "'></iframe>";
                $s = $this->keyReplaceMarkup($s, $sigfld);
            }
            if (preg_match('/^{(AcknowledgePdf):(.*):(.*)}/', substr($s, $this->keyLocation), $matches)) {
                $this->keyLength = strlen($matches[0]);
                $formname = $matches[2];
                $form_id = null;
                if (is_numeric($formname)) {
                    $form_id = $formname;
                    $formname = '';
                }
                $formtitle = text($formname . ' ' . $matches[3]);
                $pdfRow = $this->templateService->fetchTemplateForPatient($form_id, $this->pidInt);
                if (!is_array($pdfRow)) {
                    throw new RuntimeException(xlt("Template not available for this patient."));
                }
                $content_fetch = $pdfRow['template_content'] ?? '';
                $content = 'data:application/pdf;base64,' . base64_encode((string) $content_fetch);
                $sigfld = '<script>page.pdfFormName=' . js_escape($formname) . '</script>';
                $sigfld .= "<div class='d-none' id='showPdf'>\n";
                $sigfld .= "<object data='$content' name='object_pdf'" . ++$this->obj_cnt . " type='application/pdf' width='100%' height='675em'></object>\n";
                $sigfld .= '</div>';
                $sigfld .= "<a class='btn btn-link' id='pdfView' onclick='" . 'document.getElementById("showPdf").classList.toggle("d-none")' . "'>" . $formtitle . "</a>";
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{ParseAsHTML}')) {
                $this->html_flag = true;
                $s = $this->keyReplace($s, "");
            } elseif ($this->keySearch($s, '{ParseAsText}')) {
                $this->html_flag = false;
                $s = $this->keyReplace($s, '');
            } elseif ($this->keySearch($s, '{styleBlockStart}')) {
                $sigfld = "<style>";
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{styleBlockEnd}')) {
                $sigfld = "</style>";
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif (preg_match('/^\{(EncounterForm):(\w+)\}/', substr($s, $this->keyLocation), $matches)) {
                $formname = $matches[2];
                $this->keyLength = strlen($matches[0]);
                $src = $formData['encounterForm'] ?? '';
                $sigfld = "<script>page.isFrameForm=1;page.encounterFormName=" . js_escape($formname) . "</script>";
                $sigfld .= "<iframe id='encounterForm' class='lbfFrame' style='height:100vh;width:100%;border:0;' src='" . attr($this->sanitizeIframeSrc($src)) . "'></iframe>";
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif (preg_match('/^\{(TextBox):([0-9][0-9])x([0-9][0-9][0-9])\}/', substr($s, $this->keyLocation), $matches)) {
                $rows = $matches[2];
                $cols = $matches[3];
                $this->keyLength = strlen($matches[0]);
                $sigfld = '<span class="m-1">';
                $sigfld .= '<textarea name="text_area' . ++$this->ta_cnt . '" class="templateInput" rows="' . attr($rows) . '" cols="' . attr($cols) . '">' . text($formData['text_area' . $this->ta_cnt] ?? '') .
                    '</textarea>';
                $sigfld .= '</span>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{TextBox}')) { // legacy 03by040
                $sigfld = '<span class="m-1">';
                $sigfld .= '<textarea name="text_area' . ++$this->ta_cnt . '" class="templateInput" rows="3" cols="40">' . text($formData['text_area' . $this->ta_cnt] ?? '') . '</textarea>';
                $sigfld .= '</span>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{TextInput}')) {
                $sigfld = '<span class="m-1">';
                $sigfld .= '<input class="templateInput" type="text" name="text_input' . ++$this->inputs_cnt . '" style="margin:2px 2px;" value="' . attr($formData['text_input' . $this->inputs_cnt] ?? '') . '">';
                $sigfld .= '</span>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{smTextInput}')) {
                $sigfld = '<span class="m-1">';
                $sigfld .= '<input class="templateInput" type="text" style="margin:2px 2px;max-width:50px;" name="text_input' . ++$this->inputs_cnt . '"  value="' . attr($formData['text_input' . $this->inputs_cnt] ?? '') . '">';
                $sigfld .= '</span>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif (preg_match('/^\{(sizedTextInput):(\w+)\}/', substr($s, $this->keyLocation), $matches)) {
                $len = $matches[2];
                $this->keyLength = strlen($matches[0]);
                $sigfld = '<span class="m-1">';
                $sigfld .= '<input class="templateInput" type="text" name="text_input' . ++$this->inputs_cnt . '" style="margin:2px 2px;min-width:' . $len . ';" value="' . attr($formData['text_input' . $this->inputs_cnt] ?? '') . '">';
                $sigfld .= '</span>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{StandardDatePicker}')) {
                $sigfld = '<span class="m-1">';
                $sigfld .= '<input class="templateInput" type="date" name="text_input' . ++$this->inputs_cnt . '" maxlength="10" size="10" style="margin:2px 2px;" value="' . attr($formData['text_input' . $this->inputs_cnt] ?? '') . '">';
                $sigfld .= '</span>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{DatePicker}')) {
                $sigfld = '<span class="m-1">';
                $sigfld .= '<input class="templateInput datepicker" type="text" name="text_input' . ++$this->inputs_cnt . '" maxlength="10" size="10" style="margin:2px 2px;" value="' . attr($formData['text_input' . $this->inputs_cnt] ?? '') . '">';
                $sigfld .= '</span>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{DateTimePicker}')) {
                $sigfld = '<span class="m-1">';
                $sigfld .= '<input class="templateInput datetimepicker" type="text" name="text_input' . ++$this->inputs_cnt . '" maxlength="18" size="18" style="margin:2px 2px;" value="' . attr($formData['text_input' . $this->inputs_cnt] ?? '') . '">';
                $sigfld .= '</span>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{CheckMark}')) {
                $this->chk_cnt++;
                $checked = !empty($formData['check' . $this->chk_cnt] ?? '') ? "checked" : '';
                $sigfld = '<span class="mx-1">';
                $sigfld .= '<input class="checkMark" type="checkbox" name="check' . $this->chk_cnt . '" ' . $checked . ' />';
                $sigfld .= '</span>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{ynRadioGroup}')) {
                $this->grp_cnt++;
                $true = ($formData['ynradio' . $this->grp_cnt] ?? '') == 'Yes' ? "checked" : '';
                $false = ($formData['ynradio' . $this->grp_cnt] ?? '') == 'No' ? "checked" : '';
                $sigfld = '<span class="ynuGroup mr-1" id="ynradio' . $this->grp_cnt . '">';
                $sigfld .= '<label class="mx-1">' .
                    '<input class="ynRadio mr-1" type="radio" ' . $true . ' name="ynradio' . $this->grp_cnt . '" value="Yes" />' . xlt("Yes") .
                    '</label>';
                $sigfld .= '<label>' .
                    '<input class="ynRadio mr-1" type="radio" ' . $false . ' name="ynradio' . $this->grp_cnt . '" value="No" />' . xlt("No") .
                    '</label>';
                $sigfld .= '</span>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{TrueFalseRadioGroup}')) {
                $this->grp_cnt++;
                $true = ($formData['tfradio' . $this->grp_cnt] ?? '') == 'True' ? "checked" : '';
                $false = ($formData['tfradio' . $this->grp_cnt] ?? '') == 'False' ? "checked" : '';
                $sigfld = '<span class="tfuGroup mx-1" id="tfradio' . $this->grp_cnt . '">';
                $sigfld .= '<label class="mr-1">' .
                    '<input class="tfuRadio mr-1" type="radio" ' . $true . ' name="tfradio' . $this->grp_cnt . '" value="True" />' . xlt("True") .
                    '</label>';
                $sigfld .= '<label>' .
                    '<input class="tfuRadio mr-1" type="radio" ' . $false . ' name="tfradio' . $this->grp_cnt . '" value="False" />' . xlt("False") .
                    '</label>';
                $sigfld .= '</span>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif (preg_match('/^\{(RadioGroup):([\w\s]+)\}/', substr($s, $this->keyLocation), $matches)) {
                // matches {RadioGroup:caption1_caption2_caption3}
                $this->keyLength = 3 + strlen($matches[1]) + strlen($matches[2]);
                $matchesArr = explode('_', $matches[2]);
                $this->grp_cnt++;
                $radioCount = -1;
                $sigfld = '<div class="fcuGroup mx-1" id="group_radio' . $this->grp_cnt . '">';
                foreach ($matchesArr as $buttonCaption) {
                    $radioCount++;
                    $checked = ($formData['group_radio' . $this->grp_cnt] ?? '') == attr($buttonCaption) ? "checked" : '';
                    $sigfld .= '<div class="form-check mb-2">' . '<label class="form-check-label" for="group_radio' . $this->grp_cnt . '_' . $radioCount . '">' .
                        '<input class="groupRadio form-check-input" type="radio" ' . $checked . ' name="group_radio' . $this->grp_cnt . '" value="' . attr($buttonCaption) . '" id="group_radio' . $this->grp_cnt . '_' . $radioCount . '" />' .
                        xlt($buttonCaption) . '</label>' . '</div>';
                }
                $sigfld .= '</div>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif (preg_match('/^\{(RadioGroupInline):([\w\s]+)\}/', substr($s, $this->keyLocation), $matches)) {
                // matches {RadioGroupInline:caption1_caption2_caption3}
                $this->keyLength = 3 + strlen($matches[1]) + strlen($matches[2]);
                $matchesArr = explode('_', $matches[2]);
                $this->grp_cnt++;
                $radioCount = -1;
                $sigfld = '<span class="fcuGroup d-inline-flex align-items-center mx-1" id="inline_radio' . $this->grp_cnt . '">';
                foreach ($matchesArr as $buttonCaption) {
                    $radioCount++;
                    $checked = ($formData['inline_radio' . $this->grp_cnt] ?? '') == attr($buttonCaption) ? "checked" : '';
                    $sigfld .= '<label class="mr-2 d-inline-flex align-items-center">' .
                        '<input class="inline_radio mr-1" type="radio" ' . $checked . ' name="inline_radio' . $this->grp_cnt . '" value="' . attr($buttonCaption) . '" />' . xlt($buttonCaption) .
                        '</label>';
                }
                $sigfld .= '</span>';
                $s = $this->keyReplaceMarkup($s, $sigfld);
            } elseif ($this->keySearch($s, '{PatientName}')) {
                $tmp = ClinicalPlaceholders::joinNonEmpty($this->patientRow(), 'fname', 'mname', 'lname');
                $s = $this->keyReplace($s, $this->dataFixup($tmp, xl('Name')));
            } elseif ($this->keySearch($s, '{PatientID}')) {
                $s = $this->keyReplace($s, $this->dataFixup($this->ptrow['pubpid'], xl('Chart ID')));
            } elseif ($this->keySearch($s, '{Address}')) {
                $s = $this->keyReplace($s, $this->dataFixup($this->ptrow['street'], xl('Street')));
            } elseif ($this->keySearch($s, '{City}')) {
                $s = $this->keyReplace($s, $this->dataFixup($this->ptrow['city'], xl('City')));
            } elseif ($this->keySearch($s, '{State}')) {
                $s = $this->keyReplace($s, $this->dataFixup(getListItemTitle('state', $this->ptrow['state']), xl('State')));
            } elseif ($this->keySearch($s, '{Zip}')) {
                $s = $this->keyReplace($s, $this->dataFixup($this->ptrow['postal_code'], xl('Postal Code')));
            } elseif ($this->keySearch($s, '{PatientPhone}')) {
                $ptphone = (string) (
                    $this->ptrow['phone_contact']
                    ?: $this->ptrow['phone_home']
                    ?: $this->ptrow['phone_cell']
                    ?: $this->ptrow['phone_biz']
                    ?: ''
                );
                $s = $this->keyReplace($s, $this->dataFixup(PhoneNumberService::tryFormatPhone($ptphone), xl('Phone')));
            } elseif ($this->keySearch($s, '{PatientDOB}')) {
                $s = $this->keyReplace($s, $this->dataFixup(oeFormatShortDate($this->ptrow['DOB']), xl('Birth Date')));
            } elseif ($this->keySearch($s, '{PatientSex}')) {
                $s = $this->keyReplace($s, $this->dataFixup(getListItemTitle('sex', $this->ptrow['sex']), xl('Sex')));
            } elseif ($this->keySearch($s, '{DOS}')) {
                // $s = @$this->keyReplace($s, $this->dataFixup(oeFormatShortDate(substr($this->enrow['date'], 0, 10)), xl('Service Date')));     // changed DOS to todays date- add future enc DOS
                $s = @$this->keyReplace($s, $this->dataFixup(oeFormatShortDate(substr(date("Y-m-d"), 0, 10)), xl('Service Date')));
            } elseif ($this->keySearch($s, '{ChiefComplaint}')) {
                if (empty($this->enrow ?? null)) {
                    $s = $this->keyReplace($s, '');
                    continue;
                }
                $cc = $this->enrow['reason'];
                $patientid = $this->ptrow['pid'];
                $DOS = substr((string) $this->enrow['date'], 0, 10);
                // Prefer appointment comment if one is present.
                $evlist = fetchEvents($DOS, $DOS, " AND pc_pid = ? ", null, false, 0, [\OpenEMR\Services\AppointmentService::calendarPidOrNull($patientid)]);
                foreach ($evlist as $tmp) {
                    if ($tmp['pc_pid'] == $this->pid && !empty($tmp['pc_hometext'])) {
                        $cc = $tmp['pc_hometext'];
                    }
                }
                $s = $this->keyReplace($s, $this->dataFixup($cc, xl('Chief Complaint')));
            } elseif ($this->keySearch($s, '{ReferringDOC}')) {
                $tmp = ClinicalPlaceholders::joinNonEmpty($this->patientRow(), 'ur_fname', 'ur_mname', 'ur_lname');
                $s = $this->keyReplace($s, $this->dataFixup($tmp, xl('Referer')));
            } elseif ($this->keySearch($s, '{Allergies}')) {
                $tmp = generate_plaintext_field([
                    'data_type' => '24',
                    'list_id' => ''
                ], '');
                $s = $this->keyReplace($s, $this->dataFixup($tmp, xl('Allergies')));
            } elseif ($this->keySearch($s, '{Medications}')) {
                $s = $this->keyReplace($s, $this->dataFixup($this->getIssues('medication'), xl('Medications')));
            } elseif ($this->keySearch($s, '{ProblemList}')) {
                $s = $this->keyReplace($s, $this->dataFixup($this->getIssues('medical_problem'), xl('Problem List')));
            } elseif (($placeholder = ClinicalPlaceholder::at($s, $this->keyLocation)) !== null) {
                $this->keyLength = strlen($placeholder->value);
                $this->clinical ??= $this->clinicalLoader->load($this->pidInt, $this->clinicalEncounter);
                $s = $this->keyReplace($s, $this->dataFixup($this->clinical->value($placeholder), $placeholder->label()));
            } elseif ($this->keySearch($s, '{GRP}')) {     // This tag indicates the fields from here until {/GRP} are a group of fields
                // separated by semicolons. Fields with no data are omitted, and fields with
                // data are prepended with their field label from the form layout.
                ++$this->groupLevel;
                $this->groupCount = 0;
                $s = $this->keyReplace($s, '');
            } elseif ($this->keySearch($s, '{/GRP}')) {
                if ($this->groupLevel > 0) {
                    --$this->groupLevel;
                }
                $s = $this->keyReplace($s, '');
            } elseif (preg_match('/^\{ITEMSEP\}(.*?)\{\/ITEMSEP\}/', substr($s, $this->keyLocation), $matches)) {
                // This is how we specify the separator between group items in a way that
                // is independent of the document format. Whatever is between {ITEMSEP} and
                // {/ITEMSEP} is the separator string. Default is "; ".
                $itemSeparator = $matches[1];
                $this->keyLength = strlen($matches[0]);
                $s = $this->keyReplace($s, '');
            } elseif (preg_match('/^\{(LBF\w+):(\w+)\}/', substr($s, $this->keyLocation), $matches)) {
                // This handles keys like {LBFxxx:fieldid} for layout-based encounter forms.
                $formname = $matches[1];
                $fieldid = $matches[2];
                $this->keyLength = 3 + strlen($formname) + strlen($fieldid);
                $data = '';
                $currvalue = '';
                $title = '';
                $frow = sqlQuery("SELECT * FROM layout_options " . "WHERE form_id = ? AND field_id = ? LIMIT 1", [
                    $formname,
                    $fieldid
                ]);
                if (!empty($frow)) {
                    $ldrow = sqlQuery("SELECT ld.field_value " . "FROM lbf_data AS ld, forms AS f WHERE " . "f.pid = ? AND f.encounter = ? AND f.formdir = ? AND f.deleted = 0 AND " . "ld.form_id = f.form_id AND ld.field_id = ? " . "ORDER BY f.form_id DESC LIMIT 1", [
                        $this->pid,
                        $this->encounter,
                        $formname,
                        $fieldid
                    ]);
                    if (!empty($ldrow)) {
                        $currvalue = $ldrow['field_value'];
                        $title = $frow['title'];
                    }
                    if ($currvalue !== '') {
                        $data = generate_plaintext_field($frow, $currvalue);
                    }
                }
                $s = $this->keyReplace($s, $this->dataFixup($data, $title));
            } elseif (preg_match('/^\{(DEM|HIS):(\w+)\}/', substr($s, $this->keyLocation), $matches)) {
                // This handles keys like {DEM:fieldid} and {HIS:fieldid}.
                $formname = $matches[1];
                $fieldid = $matches[2];
                $this->keyLength = 3 + strlen($formname) + strlen($fieldid);
                $data = '';
                $currvalue = '';
                $title = '';
                $frow = sqlQuery("SELECT * FROM layout_options " . "WHERE form_id = ? AND field_id = ? LIMIT 1", [
                    $formname,
                    $fieldid
                ]);
                if (!empty($frow)) {
                    $tmprow = $formname === 'DEM' ? $this->ptrow : $this->hisrow;
                    if (isset($tmprow[$fieldid])) {
                        $currvalue = $tmprow[$fieldid];
                        $title = $frow['title'];
                    }
                    if ($currvalue !== '') {
                        $data = generate_plaintext_field($frow, $currvalue);
                    }
                }
                $s = $this->keyReplace($s, $this->dataFixup($data, $title));
            } elseif (preg_match('/^{(CurrentDate):(.*?)}/', substr($s, $this->keyLocation), $matches)) {
                /* defaults to ISO standard date format yyyy-mm-dd
                 * modified by string following ':' as follows
                 * 'global' will use the global date format setting
                 * 'YYYY-MM-DD', 'MM/DD/YYYY', 'DD/MM/YYYY' override the global setting
                 * anything else is ignored
                 *
                 * oeFormatShortDate($date = 'today', $showYear = true) - OpenEMR function to format
                 * date using global setting, defaults to ISO standard yyyy-mm-dd
                */
                $this->keyLength = strlen($matches[0]);
                $matched = $matches[0];
                $format = 'Y-m-d'; /* default yyyy-mm-dd */
                $currentdate = '';
                if (preg_match('/GLOBAL/i', $matched, $matches)) {
                    /* use global setting */
                    $currentdate = oeFormatShortDate(date('Y-m-d'), true);
                } elseif (
                    /* there's an overriding format */
                    preg_match('/YYYY-MM-DD/i', $matched, $matches)
                ) {
                    /* nothing to do here as this is the default format */
                } elseif (preg_match('[MM/DD/YYYY]i', $matched, $matches)) {
                    $format = 'm/d/Y';
                } elseif (preg_match('[DD/MM/YYYY]i', $matched, $matches)) {
                    $format = 'd/m/Y';
                }

                if (!$currentdate) {
                    $currentdate = date($format);  /* get the current date in specified format */
                }
                $s = $this->keyReplace($s, $this->dataFixup($currentdate, xl('Date')));
            } elseif ($this->keySearch($s, '{CurrentTime}')) {
                $format = 'H:i';  /* 24 hour clock with leading zeros */
                $currenttime = date($format); /* format to hh:mm for local time zone */
                $s = $this->keyReplace($s, $this->dataFixup($currenttime, xl('Time')));
            }
        } // End if { character found.

        return $s;
    }

    /**
     * @return array<mixed>
     */
    private function patientRow(): array
    {
        return is_array($this->ptrow) ? $this->ptrow : [];
    }

    /**
     * Check if the current location has the specified {string}.
     */
    private function keySearch(string $s, string $key): bool
    {
        $this->keyLength = strlen($key);
        if ($this->keyLength == 0) {
            return false;
        }

        return $key == substr($s, $this->keyLocation, $this->keyLength);
    }

    /**
     * Replace the {string} at the current location with the specified data.
     * Also update the location to resume scanning accordingly.
     */
    private function keyReplace(string $s, string $data): string
    {
        $this->nextLocation = $this->keyLocation + strlen($data);
        return substr($s, 0, $this->keyLocation) . $data . substr($s, $this->keyLocation + $this->keyLength);
    }

    /**
     * Replace the {string} at the current location with markup the renderer
     * built itself. A token stands in for it until after the final purify.
     */
    private function keyReplaceMarkup(string $s, string $markup): string
    {
        $token = 'oeTplMarkup' . $this->markupNonce . 'n' . count($this->markupFragments) . 'e';
        $this->markupFragments[$token] = $markup;
        return $this->keyReplace($s, $token);
    }

    /**
     * Do some final processing of field data before it's put into the document.
     *
     * @param mixed $data
     */
    private function dataFixup($data, string $title = ''): string
    {
        if (!is_string($data)) {
            $data = is_scalar($data) ? (string) $data : '';
        }
        if ($data !== '') {
            // Replace some characters that can mess up XML without assuming XML content type.
            $data = str_replace('&', '[and]', $data);
            $data = str_replace('<', '[less]', $data);
            $data = str_replace('>', '[greater]', $data);
            // Encode quotes so a value placed in an attribute stays inside it.
            $data = attr($data);
            // If in a group, include labels and separators.
            if ($this->groupLevel) {
                if ($title !== '') {
                    $data = $title . ': ' . $data;
                }

                if ($this->groupCount) {
                    $data = $this->itemSeparator . $data;
                }
                ++$this->groupCount;
            }
        }

        return $data;
    }

    /**
     * Return a string naming all issues for the specified patient and issue type.
     */
    private function getIssues(string $type): string
    {
        $tmp = '';
        $lres = sqlStatement("SELECT title, comments FROM lists WHERE " . "pid = ? AND type = ? AND enddate IS NULL " . "ORDER BY begdate", [
            OEGlobalsBag::getInstance()->get('pid'),
            $type
        ]);
        while ($lrow = sqlFetchArray($lres)) {
            if ($tmp) {
                $tmp .= '; ';
            }

            $tmp .= $lrow['title'];
            if ($lrow['comments']) {
                $tmp .= ' (' . $lrow['comments'] . ')';
            }
        }

        return $tmp;
    }

    /**
     * Un-tested for future purpose of calling templates for one time usages.
     * I have intention to add a submit button to templates for this purpose.
     * Fetch a new or existing template record.
     * Also may return rendered template if needed.
     *
     * @param mixed  $template_id record id or by name of template
     * @param string $source      'exists' = 'onsite_documents' or 'new' = 'document_templates'
     * @param bool   $render      false returns raw template with directives in place;
     */
    public function fetchTemplateDocument(mixed $template_id, string $source = 'new', bool $render = false): array
    {
        $isFetchById = is_numeric($template_id);
        if (!empty($template_id) && $source === 'new') {
            $return = $this->templateService->fetchTemplateForPatient($template_id, $this->pidInt);
            if (!is_array($return)) {
                throw new RuntimeException(xlt("Template not available for this patient."));
            }
            $template = $return['template_content'];
            if ($render) {
                $template = $this->doRender(null, $return['template_content']);
                $return['template_content'] = $template;
            }
        } elseif (!empty($template_id) && $source === 'exists') {
            if ($isFetchById) {
                $return = sqlQuery('SELECT * FROM `onsite_documents` WHERE `id` = ?', [$template_id]);
            } else { // by name
                $return = sqlQuery('SELECT * FROM `onsite_documents` WHERE `file_name` = ?', [$template_id]);
            }
            if (!is_array($return)) {
                throw new RuntimeException(xlt("No matching onsite document."));
            }
            if ($render) {
                $template = $this->doRender(null, $return['file_content'], $return['template_data']);
                $return['file_content'] = $template;
            }
        } else {
            throw new RuntimeException(xlt("Nothing to give! Missing valid fetch data."));
        }

        return $return;
    }

    /**
     * Report whether a template holds an embedded-form directive in a form `doSubs()` parses.
     * Such a document stores the form's ID in its encounter field instead of a visit.
     */
    private static function embedsForm(mixed $template): bool
    {
        return is_string($template)
            && (
                Preg::isMatch('/\{EncounterForm:\w+\}/', $template)
                || Preg::isMatch('/\{Questionnaire:.*\}/', $template)
                || Preg::isMatch('/\{QuestionnaireURLLoinc\|.*\|.*\|.*\}/', $template)
            );
    }

    /**
     * Restrict an iframe `src` to the schemes the renderer actually needs:
     * same-origin relative paths and explicit http/https URLs. Anything else
     * returns an empty string. `attr()` HTML-encodes the value but does not
     * narrow the scheme, so the narrowing happens here before substitution.
     */
    private function sanitizeIframeSrc(mixed $src): string
    {
        $raw = is_string($src) ? trim($src) : '';
        if ($raw === '') {
            return '';
        }
        // Control characters (incl. tabs and newlines) can be stripped by
        // browser URL parsers, turning e.g. "/\t/other.example" into the
        // protocol-relative "//other.example". Reject them before matching.
        if (preg_match('/[\x00-\x1F\x7F]/', $raw)) {
            return '';
        }
        // Relative paths starting with `/`, `./`, `../` or a bare segment
        // stay in the same origin. The lookahead rejects `//host` and
        // `/\host`, both of which browsers resolve as protocol-relative.
        if (preg_match('#^(?:/(?![/\\\\])|\./|\.\./)#', $raw)) {
            return $raw;
        }
        if (preg_match('#^[A-Za-z0-9_\-]+(?:\.[A-Za-z0-9_\-]+)*(?:\?.*)?$#', $raw)) {
            return $raw;
        }
        // Fully qualified URLs: accept http(s) only.
        $scheme = parse_url($raw, PHP_URL_SCHEME);
        if (is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true)) {
            return $raw;
        }
        return '';
    }
}
