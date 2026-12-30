<?php

/**
 * Patient custom report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Tony McCormick <tony@mi-squared.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017-2020 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");
$srcdir = \OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir();
$session = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
$pid = $session->get('pid', 0);
$patientId = is_numeric($pid) ? (int) $pid : 0;
require_once($srcdir . "/options.inc.php");
require_once($srcdir . "/report.inc.php");
require_once $srcdir . '/ESign/Api.php';
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->get("include_root") . "/orders/single_order_results.inc.php");
require_once($srcdir . "/appointments.inc.php");
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getProjectDir() . "/controllers/C_Document.class.php");

use Composer\Pcre\Preg;
use ESign\Api;
use Mpdf\Mpdf;
use Mpdf\MpdfException;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\EncounterSensitivityGuard;
use OpenEMR\Common\Forms\FormReportRenderer;
use OpenEMR\Common\Forms\PatientReportFormTitles;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Lists\IssueTypeRegistry;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use OpenEMR\Documents\ReportArchive;
use OpenEMR\Documents\ReportDocumentExtension;
use OpenEMR\Documents\ReportImageUrl;
use OpenEMR\MedicalDevice\MedicalDevice;
use OpenEMR\Pdf\ConfigMpdf;
use OpenEMR\Services\EmployerService;
use OpenEMR\Services\FacilityService;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;


if (!AclMain::aclCheckCore('patients', 'pat_rep')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/pat_rep: Custom Report", xl("Custom Report"));
}

$facilityService = new FacilityService();

$ISSUE_TYPES = IssueTypeRegistry::issueTypes();
/** @var array<string, mixed> $insurance_data_array */
$insurance_data_array = OEGlobalsBag::getInstance()->get('insurance_data_array', []);

$archive = null;
$tback = '';
$tmp_files_remove = [];
$prevIssueType = '';
$v_js_includes = OEGlobalsBag::getInstance()->getString('v_js_includes');

// For those who care that this is the patient report.
OEGlobalsBag::getInstance()->set('PATIENT_REPORT_ACTIVE', true);

$PDF_OUTPUT = empty($_POST['pdf']) ? 0 : intval($_POST['pdf']);
$PDF_FAX = empty($_POST['fax']) ? 0 : intval($_POST['fax']);
if ($PDF_FAX) {
    $PDF_OUTPUT = 1;
}

if ($PDF_OUTPUT) {
    $config_mpdf = ConfigMpdf::getConfigMpdf();
    // special settings for patient custom report that are necessary for mpdf
    $config_mpdf['margin_top'] *= 1.5;
    $config_mpdf['margin_bottom'] *= 1.5;
    $config_mpdf['margin_header'] = OEGlobalsBag::getInstance()->getInt('pdf_top_margin');
    $config_mpdf['margin_footer'] =  OEGlobalsBag::getInstance()->getInt('pdf_bottom_margin');
    $pdf = new mPDF($config_mpdf);
    if ($session->get('language_direction') == 'rtl') {
        $pdf->SetDirectionality('rtl');
    }
    ob_start();
} // end pdf conditional.

// get various authorization levels
$auth_notes_a = AclMain::aclCheckCore('encounters', 'notes_a');
$auth_notes = AclMain::aclCheckCore('encounters', 'notes');
$auth_coding_a = AclMain::aclCheckCore('encounters', 'coding_a');
$auth_coding = AclMain::aclCheckCore('encounters', 'coding');
$auth_relaxed = AclMain::aclCheckCore('encounters', 'relaxed');
$auth_med = AclMain::aclCheckCore('patients', 'med');
$auth_demo = AclMain::aclCheckCore('patients', 'demo');

$esignApi = new Api();

$printable = !empty($_GET['printable']);
if ($PDF_OUTPUT) {
    $printable = true;
}

unset($_GET['printable']);

// Number of columns in tables for insurance and encounter forms.
$N = $PDF_OUTPUT ? 4 : 6;

$first_issue = 1;

function getContent()
{
    global $web_root, $webserver_root;
    $content = ob_get_clean();
    // Fix a nasty mPDF bug - it ignores document root!
    $i = 0;
    $wrlen = strlen((string) $web_root);
    $wsrlen = strlen((string) $webserver_root);
    while (true) {
        $i = stripos($content, " src='/", $i + 1);
        if ($i === false) {
            break;
        }

        if (
            substr($content, $i + 6, $wrlen) === $web_root &&
            substr($content, $i + 6, $wsrlen) !== $webserver_root
        ) {
            $content = substr($content, 0, $i + 6) . $webserver_root . substr($content, $i + 6 + $wrlen);
        }
    }

    return $content;
}

?>

<?php if ($PDF_OUTPUT) { ?>
    <?php echo Header::setupAssets(['pdf-style', 'esign-theme-only']); ?>
<?php } else { ?>
<html>
<head>
    <?php Header::setupHeader(['esign-theme-only', 'search-highlight']); ?>
<?php } ?>

    <?php // do not show stuff from report.php in forms that is encapsulated
    // by div of navigateLink class. Specifically used for CAMOS, but
    // can also be used by other forms that require output in the
    // encounter listings output, but not in the custom report. ?>

    <style>
      div.navigateLink {
        display: none;
      }

      .hilite2 {
        background-color: transparent;
      }

      .hilite, mark, .next {
        background-color: var(--yellow);
      }

      img {
        max-width: 700px;
      }
    </style>

    <?php if (!$PDF_OUTPUT) { ?>
        <?php // if the track_anything form exists, then include the styling
        if (file_exists(__DIR__ . "/../../forms/track_anything/style.css")) { ?>
            <?php echo Header::setupAssets(['track-anything']); ?>
        <?php } ?>

</head>
    <?php } ?>

<body>
    <div class="container">
        <div id="report_custom w-100">  <!-- large outer DIV -->
            <?php
            $ar = count($_GET) > 0 ? $_GET : $_POST;
            $formTitles = PatientReportFormTitles::fromRegistry();

            if ($printable) {
                if ($session->get('pc_facility')) {
                    $facility = $facilityService->getById($session->get('pc_facility'));
                } else {
                    $facility = $facilityService->getPrimaryBillingLocation();
                }

                /******************************************************************/
                // Setup Headers and Footers for mPDF only Download
                if ($PDF_OUTPUT) {
                    echo genPatientHeaderFooter($pid);
                }

                // Use logo if it exists as 'practice_logo.gif' in the site dir
                // old code used the global custom dir which is no longer a valid
                $practice_logo = "";
                $plogo = glob(\OpenEMR\Core\OEGlobalsBag::getInstance()->getString('OE_SITE_DIR') . "/images/*");// let's give the user a little say in image format.
                $plogo = preg_grep('~practice_logo\.(gif|png|jpg|jpeg)$~i', $plogo);
                if (!empty($plogo)) {
                    $k = array_key_first($plogo);
                    $practice_logo = $plogo[$k];
                }

                $logo = "";
                if (file_exists($practice_logo)) {
                    $logo = OEGlobalsBag::getInstance()->get('OE_SITE_WEBROOT') . "/images/" . basename((string) $practice_logo);
                }

                echo genFacilityTitle(getPatientName($pid), $session->get('pc_facility'), $logo); ?>

            <?php } else { // not printable
                ?>
                <div class="border-bottom fixed-top px-5 pt-4 report_search_bar">
                    <div class="row">
                        <div class="col-md">
                            <input type="text" class="form-control" onkeyup="clear_last_visit();remove_mark_all();find_all();" name="search_element" id="search_element" />
                        </div>
                        <div class="col-md">
                            <div class="btn-group">
                                <button type="button" class="btn btn-primary btn-search" onClick="clear_last_visit();remove_mark_all();find_all();"><?php echo xlt('Find'); ?></button>
                                <button type="button" class="btn btn-primary" onClick="next_prev('prev');"><?php echo xlt('Prev'); ?></button>
                                <button type="button" class="btn btn-primary" onClick="next_prev('next');"><?php echo xlt('Next'); ?></button>
                            </div>
                        </div>
                        <div class="col-md">
                            <span><?php echo xlt('Match case'); ?></span>
                            <input type="checkbox" onClick="clear_last_visit();remove_mark_all();find_all();" name="search_case" id="search_case" />
                        </div>
                        <div class="col-md mb-2">
                            <span class="text font-weight-bold"><?php echo xlt('Search In'); ?>:</span>
                            <br />
                            <?php
                            $form_id_arr = [];
                            $form_dir_arr = [];
                            $last_key = '';
                            foreach ($ar as $key_search => $val_search) {
                                if ($key_search == 'pdf' || $key_search == '') {
                                    continue;
                                }

                                if (($auth_notes_a || $auth_notes || $auth_coding_a || $auth_coding || $auth_med || $auth_relaxed)) {
                                    $formMatch = [];
                                    if (Preg::isMatch('/^(.*)_(\d+)$/', (string) $key_search, $formMatch)) {
                                        $form_id_arr[] = $formMatch[2];
                                        $form_dir_arr[] = $formMatch[1];
                                    }
                                }
                            }

                            $rows = [];
                            if ($patientId > 0 && $form_id_arr !== []) {
                                $rows = QueryUtils::fetchRecords(
                                    'SELECT DISTINCT form_name, formdir, encounter FROM forms WHERE pid = ? AND deleted = 0 AND form_id IN ('
                                    . implode(', ', array_fill(0, count($form_id_arr), '?'))
                                    . ') AND formdir IN ('
                                    . implode(', ', array_fill(0, count($form_dir_arr), '?'))
                                    . ')',
                                    array_merge([$patientId], $form_id_arr, $form_dir_arr)
                                );
                                $searchSensitivityGuard = new EncounterSensitivityGuard();
                                $rows = array_values(array_filter(
                                    $rows,
                                    static function (array $row) use ($patientId, $searchSensitivityGuard, $auth_med): bool {
                                        $directory = is_string($row['formdir'] ?? null) ? $row['formdir'] : '';
                                        // A procedure order form name holds the procedure names and the order date.
                                        if ($directory === 'procedure_order' && !$auth_med) {
                                            return false;
                                        }
                                        if (str_starts_with($directory, 'LBF')) {
                                            $lbfAco = QueryUtils::fetchSingleValue(
                                                "SELECT grp_aco_spec FROM layout_group_properties WHERE grp_form_id = ? AND grp_group_id = ''",
                                                'grp_aco_spec',
                                                [$directory]
                                            );
                                            if (is_string($lbfAco) && $lbfAco !== '' && !AclMain::aclCheckAcoSpec($lbfAco)) {
                                                return false;
                                            }
                                        } elseif ($directory !== 'newpatient' && !AclMain::aclCheckForm($directory)) {
                                            return false;
                                        }
                                        // Forms saved outside an encounter, such as portal questionnaires, use encounter 0.
                                        $encounter = $row['encounter'] ?? null;
                                        if (!is_numeric($encounter)) {
                                            return false;
                                        }
                                        return $searchSensitivityGuard->mayOpen($patientId, (int) $encounter);
                                    }
                                ));
                            }
                            echo "<select multiple size='4' class='form-control' id='forms_to_search' onchange='clear_last_visit();remove_mark_all();find_all();' >";
                            $seenSearchForms = [];
                            foreach ($rows as $res_forms_ids) {
                                $directory = is_string($res_forms_ids['formdir'] ?? null) ? $res_forms_ids['formdir'] : '';
                                $storedName = is_string($res_forms_ids['form_name'] ?? null) ? $res_forms_ids['form_name'] : null;
                                // The query also returns the encounter, so one form type
                                // used in several encounters comes back once per encounter.
                                $searchKey = $directory . "\0" . ($storedName ?? '');
                                if (isset($seenSearchForms[$searchKey])) {
                                    continue;
                                }
                                $seenSearchForms[$searchKey] = true;
                                echo "<option value='" . attr($directory) . "' selected>" . text($formTitles->title($directory, $storedName)) . "</option>";
                            }
                            echo "</select>";
                            ?>
                        </div>
                        <div class="col-md">
                            <span id='alert_msg' class='text-danger'></span>
                        </div>
                    </div>
                </div>
                <div id="backLink">
                    <a href="patient_report.php" onclick='top.restoreSession()'>
                        <span class='title'><?php echo xlt('Patient Report'); ?></span>
                        <span class='back'><?php echo text($tback); ?></span>
                    </a>
                </div>
                <br />
                <br />
                <a href="custom_report.php?printable=1&<?php echo http_build_query($ar); ?>" class='link_submit' target='new' onclick='top.restoreSession()'>
                    [<?php echo xlt('Printable Version'); ?>]
                </a>
            <?php } // end not printable ?>

            <?php

            $reportRenderer = new FormReportRenderer();

            // include ALL form's report.php files
            $inclookupres = sqlStatement("select distinct formdir from forms where pid = ? AND deleted=0", [$pid]);
            while ($result = sqlFetchArray($inclookupres)) {
                $formdir = $result['formdir'];
            }

            if ($PDF_OUTPUT) {
                $tmp_files_remove = [];
            }

            // For each form field from patient_report.php...
            //
            foreach ($ar as $key => $val) {
                if (in_array($key, ['pdf', 'fax'], true)) {
                    continue;
                }

                // These are the top checkboxes (demographics, allergies, etc.).
                //
                if (stristr((string) $key, "include_")) {
                    if ($val == "recurring_days") {
                        // / label/header for recurring days
                        echo "<hr />";
                        echo "<div class='text' id='appointments'>\n";
                        print "<h4>" . xlt('Recurrent Appointments') . ":</h4>";

                        // fetch the data of the recurring days
                        $recurrences = fetchRecurrences($pid);

                        // print the recurring days to screen
                        if (empty($recurrences)) { // if there are no recurrent appointments:
                            echo "<div class='text' >";
                            echo "<span>" . xlt('None{{Appointment}}') . "</span>";
                            echo "</div>";
                            echo "<br />";
                        } else {
                            foreach ($recurrences as $row) {
                                // checks if there are recurrences and if they are current (git didn't end yet)
                                if (!recurrence_is_current($row['pc_endDate'])) {
                                    continue;
                                }

                                echo "<div class='text' >";
                                echo "<span>" . xlt('Appointment Category') . ': ' . xlt($row['pc_catname']) . "</span>";
                                echo "<br />";
                                echo "<span>" . xlt('Recurrence') . ': ' . text($row['pc_recurrspec']) . "</span>";
                                echo "<br />";

                                if (ends_in_a_week($row['pc_endDate'])) {
                                    echo "<span class='text-danger'>" . xlt('End Date') . ': ' . text($row['pc_endDate']) . "</span>";
                                } else {
                                    echo "<span>" . xlt('End Date') . ': ' . text($row['pc_endDate']) . "</span>";
                                }

                                echo "</div>";
                                echo "<br />";
                            }
                        }

                        echo "</div><br />";
                    } elseif ($val == "demographics") {
                        echo "<hr />";
                        echo "<div class='text demographics' id='DEM'>\n";
                        print "<h4>" . xlt('Patient Data') . ":</h4>";
                        $result1 = getPatientData($pid);
                        $result2 = (new EmployerService())->getMostRecentEmployerData($pid);
                        echo "   <div class='table-responsive'><table class='table'>\n";
                        display_layout_rows('DEM', $result1, $result2);
                        echo "   </table></div>\n";
                        echo "</div>\n";
                    } elseif ($val == "history") {
                        echo "<hr />";
                        echo "<div class='text history' id='HIS'>\n";
                        if (AclMain::aclCheckCore('patients', 'med')) {
                            print "<h4>" . xlt('History Data') . ":</h4>";
                            $result1 = getHistoryData($pid);
                            echo "   <table>\n";
                            display_layout_rows('HIS', $result1);
                            echo "   </table>\n";
                        }

                        echo "</div>";
                    } elseif ($val == "insurance") {
                        echo "<hr />";
                        echo "<div class='text insurance'>";
                        echo "<h4>" . xlt('Insurance Data') . ":</h4>";
                        print "<br /><span class='font-weight-bold'>" . xlt('Primary Insurance Data') . ":</span><br />";
                        printRecDataOne($insurance_data_array, getRecInsuranceData($pid, "primary"), $N);
                        print "<span class='font-weight-bold'>" . xlt('Secondary Insurance Data') . ":</span><br />";
                        printRecDataOne($insurance_data_array, getRecInsuranceData($pid, "secondary"), $N);
                        print "<span class='font-weight-bold'>" . xlt('Tertiary Insurance Data') . ":</span><br />";
                        printRecDataOne($insurance_data_array, getRecInsuranceData($pid, "tertiary"), $N);
                        echo "</div>";
                    } elseif ($val == "billing") {
                        echo "<hr />";
                        echo "<div class='text billing'>";
                        print "<h4>" . xlt('Billing Information') . ":</h4>";
                        if (!empty($ar['newpatient']) && count($ar['newpatient']) > 0) {
                            $billings = [];
                            echo "<div class='table-responsive'><table class='table'>";
                            echo "<tr><td class='font-weight-bold'>" . xlt('Code') . "</td><td class='font-weight-bold'>" . xlt('Fee') . "</td></tr>\n";
                            $total = 0.00;
                            $copays = 0.00;
                            $billingSensitivityGuard = new EncounterSensitivityGuard();
                            foreach ($ar['newpatient'] as $be) {
                                $ta = explode(":", (string) $be);
                                $billingEncounter = isset($ta[1]) && ctype_digit($ta[1]) ? (int) $ta[1] : 0;
                                if ($billingEncounter <= 0 || !$billingSensitivityGuard->mayOpen($patientId, $billingEncounter)) {
                                    continue;
                                }
                                $billing = getPatientBillingEncounter($pid, $billingEncounter);
                                $billings[] = $billing;
                                foreach ($billing as $b) {
                                    echo "<tr>\n";
                                    echo "<td class='text'>";
                                    echo text($b['code_type']) . ":\t" . text($b['code']) . "&nbsp;" . text($b['modifier']) . "&nbsp;&nbsp;&nbsp;" . text($b['code_text']) . "&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;";
                                    echo "</td>\n";
                                    echo "<td class='text'>";
                                    echo text(oeFormatMoney($b['fee']));
                                    echo "</td>\n";
                                    echo "</tr>\n";
                                    $total += $b['fee'];
                                    if ($b['code_type'] == "COPAY") {
                                        $copays += $b['fee'];
                                    }
                                }
                            }

                            echo "<tr><td>&nbsp;</td></tr>";
                            echo "<tr><td class='font-weight-bold'>" . xlt('Sub-Total') . "</td><td class='text'>" . text(oeFormatMoney($total + abs($copays))) . "</td></tr>";
                            echo "<tr><td class='font-weight-bold'>" . xlt('Paid') . "</td><td class='text'>" . text(oeFormatMoney(abs($copays))) . "</td></tr>";
                            echo "<tr><td class='font-weight-bold'>" . xlt('Total') . "</td><td class='text'>" . text(oeFormatMoney($total)) . "</td></tr>";
                            echo "</table></div>";
                            echo "<pre>";
                            echo "</pre>";
                        } else {
                            printPatientBilling($pid);
                        }

                        echo "</div>\n"; // end of billing DIV
                    } elseif ($val == "immunizations") {
                        if (AclMain::aclCheckCore('patients', 'med')) {
                            echo "<hr />";
                            echo "<div class='text immunizations'>\n";
                            print "<h4>" . xlt('Patient Immunization') . ":</h4>";
                            $sql = "select i1.immunization_id, i1.administered_date, substring(i1.note,1,20) as immunization_note, c.code_text_short " .
                                " from immunizations i1 " .
                                " left join code_types ct on ct.ct_key = 'CVX' " .
                                " left join codes c on c.code_type = ct.ct_id AND i1.cvx_code = c.code " .
                                " where i1.patient_id = ? and i1.added_erroneously = 0 " .
                                " order by administered_date desc";
                            $result = sqlStatement($sql, [$pid]);
                            while ($row = sqlFetchArray($result)) {
                                // Figure out which name to use (ie. from cvx list or from the custom list)
                                if (OEGlobalsBag::getInstance()->getBoolean('use_custom_immun_list')) {
                                    $vaccine_display = generate_display_field(['data_type' => '1', 'list_id' => 'immunizations'], $row['immunization_id']);
                                } else {
                                    if (!empty($row['code_text_short'])) {
                                        $vaccine_display = xlt($row['code_text_short']);
                                    } else {
                                        $vaccine_display = generate_display_field(['data_type' => '1', 'list_id' => 'immunizations'], $row['immunization_id']);
                                    }
                                }

                                echo text($row['administered_date']) . " - " . $vaccine_display;
                                if ($row['immunization_note']) {
                                    echo " - " . text($row['immunization_note']);
                                }

                                echo "<br />\n";
                            }

                            echo "</div>\n";
                        }

                        // communication report
                    } elseif ($val == "batchcom") {
                        echo "<hr />";
                        echo "<div class='text transactions'>\n";
                        print "<h4>" . xlt('Patient Communication sent') . ":</h4>";
                        $sql = "SELECT concat( 'Messsage Type: ', batchcom.msg_type, ', Message Subject: ', batchcom.msg_subject, ', Sent on:', batchcom.msg_date_sent ) AS batchcom_data, batchcom.msg_text, concat( users.fname, users.lname ) AS user_name FROM `batchcom` JOIN `users` ON users.id = batchcom.sent_by WHERE batchcom.patient_id=?";
                        $result = sqlStatement($sql, [$pid]);
                        while ($row = sqlFetchArray($result)) {
                            echo text($row['batchcom_data']) . ", By: " . text($row['user_name']) . "<br />Text:<br /> " . text($row['msg_txt']) . "<br />\n";
                        }

                        echo "</div>\n";
                    } elseif ($val == "notes") {
                        echo "<hr />";
                        echo "<div class='text notes'>\n";
                        print "<h4>" . xlt('Patient Notes') . ":</h4>";
                        printPatientNotes($pid);
                        echo "</div>";
                    } elseif ($val == "transactions") {
                        echo "<hr />";
                        echo "<div class='text transactions'>\n";
                        print "<h4>" . xlt('Patient Transactions') . ":</h4>";
                        printPatientTransactions($pid);
                        echo "</div>";
                    }
                } else {
                    // Documents is an array of checkboxes whose values are document IDs.
                    //
                    if ($key == "documents") {
                        if ($patientId <= 0 || !is_array($val)) {
                            continue;
                        }
                        echo "<hr />";
                        echo "<div class='text documents'>";
                        foreach ($val as $valvalue) {
                            $document_id = $valvalue;
                            if (!is_numeric($document_id)) {
                                continue;
                            }

                            $d = new Document($document_id);
                            $foreignRaw = $d->get_foreign_id();
                            $foreignId = is_int($foreignRaw) ? $foreignRaw : null;
                            if ($foreignId === null && is_string($foreignRaw) && ctype_digit($foreignRaw)) {
                                $foreignId = (int) $foreignRaw;
                            }
                            if ($foreignId !== $patientId || $d->is_deleted() || !$d->can_access()) {
                                continue;
                            }
                            $fname = basename((string) $d->get_name());
                            $extension = strtolower(substr($fname, strrpos($fname, ".")));
                            // Go by what the file is, not what it is named. Only the PDF render reads the
                            // file here; on screen the stored type is enough to pick a link or an image.
                            $documentContent = null;
                            if (!in_array($extension, ['.pdf', '.txt'], true)) {
                                if ($PDF_OUTPUT) {
                                    $tempCDoc = new DocumentController();
                                    $tempCDoc->onReturnRetrieveKey();
                                    $ownerPid = $d->get_foreign_id();
                                    $documentContent = $tempCDoc->retrieve_action(is_numeric($ownerPid) ? (string) $ownerPid : null, $document_id, false, true, true, true);
                                }
                                $extension = ReportDocumentExtension::resolve($extension, $d->get_mimetype(), $documentContent);
                            }
                            if ($extension !== '.pdf') { // Will print pdf header within pdf import
                                echo "<h5>" . xlt('Document') . " '" . text($fname) . "-" . text($d->get_id()) . "'</h5>";
                            }

                            $notes = $d->get_notes();
                            if (!empty($notes)) {
                                echo "<div class='table-responsive'><table class='table'>";
                            }

                            foreach ($notes as $note) {
                                echo '<tr>';
                                echo '<td>' . xlt('Note') . ' #' . text($note->get_id()) . '</td>';
                                echo '</tr>';
                                echo '<tr>';
                                echo '<td>' . xlt('Date') . ': ' . text(oeFormatShortDate($note->get_date())) . '</td>';
                                echo '</tr>';
                                echo '<tr>';
                                echo '<td>' . text($note->get_note()) . '<br /><br /></td>';
                                echo '</tr>';
                            }

                            if (!empty($notes)) {
                                echo "</table></div>";
                            }

                            if (in_array($extension, [".png", ".jpg", ".jpeg", ".gif"], true)) {
                                if ($PDF_OUTPUT) {
                                    // OK to link to the image file because it will be accessed by the
                                    // mPDF parser and not the browser.
                                    $tempDocC = new DocumentController();
                                    $tempDocC->onReturnRetrieveKey();
                                    $fileTemp = $documentContent ?? $tempDocC->retrieve_action((string) $patientId, $document_id, false, true, true, true);
                                    // tmp file in ../documents/temp since need to be available via webroot
                                    $from_file_tmp_web_name = tempnam(OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . '/documents/temp', "oer");
                                    file_put_contents($from_file_tmp_web_name, $fileTemp);
                                    echo "<img src='$from_file_tmp_web_name'";
                                    // Flag images with excessive width for possible stylesheet action.
                                    $asize = getimagesize($from_file_tmp_web_name);
                                    if ($asize[0] > 750) {
                                        echo " class='bigimage'";
                                    }
                                    $tmp_files_remove[] = $from_file_tmp_web_name;
                                    echo " /><br /><br />";
                                } else {
                                    $imageUrl = ReportImageUrl::original(OEGlobalsBag::getInstance()->getWebRoot(), $pid, (string) $document_id);
                                    echo "<img src='" . attr($imageUrl) . "'><br /><br />";
                                }
                            } else {
                                // Most clinic documents are expected to be PDFs, and in that happy case
                                // we can avoid the lengthy image conversion process.
                                if ($PDF_OUTPUT && $extension === ".pdf") {
                                    echo "</div></div>\n"; // HTML to PDF conversion will fail if there are open tags.
                                    $content = getContent();
                                    $pdf->writeHTML($content); // catch up with buffer.
                                    $err = '';
                                    $pdfTemp = null;
                                    $from_file_tmp_name = null;
                                    try {
                                        // below header isn't being used. missed maybe!
                                        $pg_header = "<span>" . xlt('Document') . " " . text($fname) . "-" . text($d->get_id()) . "</span>";
                                        $tempDocC = new DocumentController();
                                        $tempDocC->onReturnRetrieveKey();
                                        $pdfTemp = $documentContent ?? $tempDocC->retrieve_action((string) $patientId, $document_id, false, true, true, true);
                                        // tmp file in temporary_files_dir
                                        $from_file_tmp_name = (new Filesystem())->tempnam(OEGlobalsBag::getInstance()->getString('temporary_files_dir'), 'oer');
                                        file_put_contents($from_file_tmp_name, $pdfTemp);

                                        $pagecount = $pdf->setSourceFile($from_file_tmp_name);
                                        for ($i = 0; $i < $pagecount; ++$i) {
                                            $pdf->AddPage();
                                            $itpl = $pdf->importPage($i + 1);
                                            $pdf->useTemplate($itpl);
                                        }
                                    } catch (\Throwable) {
                                        // chances are PDF is > v1.4 and compression level not supported.
                                        // regardless, we're here so lets dispose in different way.
                                        $err = "<span>" . xlt('PDF Document Parse Error and not included. Check if included in archive.') . " : " . text($fname) . "</span>";
                                        $pdf->writeHTML($err);
                                        // A fax sends only the report, so it has no archive to put the file in.
                                        if ($PDF_FAX !== 1 && is_string($pdfTemp) && $pdfTemp !== '') {
                                            $archive ??= new ReportArchive(OEGlobalsBag::getInstance()->getString('temporary_files_dir'), new Filesystem());
                                            $archive->add(str_ends_with(strtolower($fname), '.pdf') ? $fname : $fname . '.pdf', $pdfTemp);
                                        }
                                    } finally {
                                        if (isset($from_file_tmp_name)) {
                                            unlink($from_file_tmp_name);
                                        }
                                        // Make sure whatever follows is on a new page. Maybe!
                                        // okay if not a series of pdfs so if so need @todo
                                        if (empty($err)) {
                                            $pdf->AddPage();
                                        }
                                        // Resume output buffering and the above-closed tags.
                                        ob_start();
                                        echo "<div><div class='text documents'>\n";
                                    }
                                } elseif ($extension === ".txt") {
                                    echo "<pre>";
                                    $tempDocC = new DocumentController();
                                    $tempDocC->onReturnRetrieveKey();
                                    $textTemp = $tempDocC->retrieve_action((string) $patientId, $document_id, false, true, true, true);
                                    echo text($textTemp);
                                    echo "</pre>";
                                } else {
                                    if ($PDF_OUTPUT) {
                                        // OK to link to the image file because it will be accessed by the mPDF parser and not the browser.
                                        $tempDocC = new DocumentController();
                                        $tempDocC->onReturnRetrieveKey();
                                        $fileTemp = $tempDocC->retrieve_action((string) $patientId, $document_id, false, false, true, true);
                                        // tmp file in ../documents/temp since need to be available via webroot
                                        $from_file_tmp_web_name = tempnam(OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . '/documents/temp', "oer");
                                        file_put_contents($from_file_tmp_web_name, $fileTemp);
                                        echo "<img src='$from_file_tmp_web_name'><br /><br />";
                                        $tmp_files_remove[] = $from_file_tmp_web_name;
                                    } else {
                                        if ($extension === '.pdf' || $extension === '.zip') {
                                            echo "<strong>" . xlt('Available Document') . ":</strong><em> " . text($fname) . "</em><br />";
                                        } else {
                                            $imageUrl = ReportImageUrl::converted(OEGlobalsBag::getInstance()->getWebRoot(), $pid, (string) $document_id);
                                            echo "<img src='" . attr($imageUrl) . "'><br /><br />";
                                        }
                                    }
                                }
                            } // end if-else
                        } // end Documents loop
                        echo "</div>";
                    } elseif ($key == "procedures") { // Procedures is an array of checkboxes whose values are procedure order IDs.
                        // generate_order_report() checks patients/med, and the order form needs its registry permission.
                        if ($auth_med && AclMain::aclCheckForm('procedure_order') && $patientId > 0 && is_array($val)) {
                            echo "<hr />";
                            echo "<div class='text documents'>";
                            foreach ($val as $poid) {
                                if (!is_int($poid) && (!is_string($poid) || !ctype_digit($poid))) {
                                    continue;
                                }
                                $orderId = (int) $poid;
                                if ($orderId <= 0) {
                                    continue;
                                }
                                $ownedOrder = QueryUtils::querySingleRow(
                                    "SELECT encounter_id FROM `procedure_order` WHERE `procedure_order_id` = ? AND `patient_id` = ?",
                                    [$orderId, $patientId]
                                );
                                if (!is_array($ownedOrder)) {
                                    continue;
                                }
                                $orderEncounter = $ownedOrder['encounter_id'] ?? null;
                                $orderEncounterId = is_numeric($orderEncounter) ? (int) $orderEncounter : 0;
                                if ($orderEncounterId > 0 && !(new EncounterSensitivityGuard())->mayOpen($patientId, $orderEncounterId)) {
                                    continue;
                                }
                                if (!OEGlobalsBag::getInstance()->getBoolean('esign_report_show_only_signed')) {
                                    echo '<h4>' . xlt('Procedure Order') . ':</h4>';
                                    echo "<br />\n";
                                    generate_order_report($orderId, false, !$PDF_OUTPUT);
                                    echo "<br />\n";
                                }
                            }
                            echo "</div>";
                        }
                    } elseif (str_starts_with((string) $key, "issue_")) {
                        if (!$auth_med || $patientId <= 0) {
                            continue;
                        }
                        $issueMatch = [];
                        if (!Preg::isMatch('/^issue_(\d+)$/', (string) $key, $issueMatch)) {
                            continue;
                        }
                        $rowid = $issueMatch[1];
                        $irow = QueryUtils::querySingleRow(
                            <<<'SQL'
                            SELECT
                                lists.type,
                                lists.title,
                                lists.comments,
                                lists.diagnosis,
                                lists.udi_data,
                                medications.drug_dosage_instructions
                            FROM
                                lists
                            LEFT JOIN (
                                SELECT
                                    id AS lists_medication_id,
                                    list_id,
                                    drug_dosage_instructions
                                FROM
                                    lists_medication
                            ) medications ON medications.list_id = lists.id
                            WHERE
                                lists.id = ?
                                AND lists.pid = ?
                            SQL,
                            [$rowid, $patientId]
                        );
                        if (!is_array($irow)) {
                            continue;
                        }
                        // The Issues screen hides a type whose aco_spec the user lacks.
                        // patients/med alone does not grant a type with its own permission.
                        $issueType = is_string($irow['type'] ?? null) ? $irow['type'] : '';
                        if (!AclMain::aclCheckIssue($issueType)) {
                            continue;
                        }

                        // display patient Issues
                        if ($first_issue) {
                            $prevIssueType = 'asdf1234!@#$'; // random junk so as to not match anything
                            $first_issue = 0;
                            echo "<hr />";
                            echo "<h4>" . xlt("Issues") . "</h4>";
                        }

                        $diagnosis = $irow['diagnosis'];
                        if ($prevIssueType != $irow['type']) {
                            // output a header for each Issue Type we encounter
                            $disptype = $ISSUE_TYPES[$irow['type']][0] ?? '';
                            echo "<div class='issue_type font-weight-bold'><h5>" . text($disptype) . ":</h5></div>\n";
                            $prevIssueType = $irow['type'];
                        }

                        echo "<div class='text issue'>";
                        if ($prevIssueType == "medical_device") {
                            echo "<span class='issue_title'><span class='font-weight-bold'>" . xlt('Title') . ": </span>" . text($irow['title']) . "</span><br>";
                            echo "<span class='issue_title'>" . (new MedicalDevice($irow['udi_data']))->fullOutputHtml() . "</span>";
                            echo "<span class='issue_comments'> " . text($irow['comments']) . "</span><br><br>\n";
                        } else {
                            echo "<span class='issue_title font-weight-bold'>" . text($irow['title']) . ":</span>";
                            echo "<span class='issue_comments'> " . text($irow['comments']) . "</span>\n";
                            if ($prevIssueType == "medication") {
                                echo "<span class='issue_dosage_instructions'> " . text($irow['drug_dosage_instructions']) . "</span>\n";
                            }
                        }

                        // Show issue's chief diagnosis and its description:
                        if ($diagnosis) {
                            echo "<div class='text issue_diag'>";
                            echo "[" . xlt('Diagnosis') . "]<br />";
                            $dcodes = explode(";", (string) $diagnosis);
                            foreach ($dcodes as $dcode) {
                                echo "<span class='italic'>" . text($dcode) . "</span>: ";
                                echo text(lookup_code_descriptions($dcode)) . "<br />\n";
                            }

                            echo "</div>";
                        }

                        // Supplemental data for GCAC or Contraception issues.
                        if ($irow['type'] == 'ippf_gcac') {
                            echo "   <div class='table-responsive'><table class='table'>\n";
                            display_layout_rows('GCA', sqlQuery("SELECT * FROM lists_ippf_gcac WHERE id = ?", [$rowid]));
                            echo "   </table></div>\n";
                        } elseif ($irow['type'] == 'contraceptive') {
                            echo "   <div class='table-responsive'><table class='table'>\n";
                            display_layout_rows('CON', sqlQuery("SELECT * FROM lists_ippf_con WHERE id = ?", [$rowid]));
                            echo "   </table></div>\n";
                        }

                        echo "</div>\n"; // end the issue DIV
                    } else {
                        // we have an "encounter form" form field whose name is like
                        // dirname_formid, with a value which is the encounter ID.
                        //
                        // display encounter forms, encoded as a POST variable
                        // in the format: <formdirname_formid>=<encounterID>

                        if ($patientId > 0 && ($auth_notes_a || $auth_notes || $auth_coding_a || $auth_coding || $auth_med || $auth_relaxed)) {
                            $formMatch = [];
                            if (!is_scalar($val) || !Preg::isMatch('/^(.*)_(\d+)$/', (string) $key, $formMatch)) {
                                continue;
                            }
                            $res = $formMatch;
                            $form_encounter = (string) $val;
                            $form_id = $res[2];
                            $ownedForm = QueryUtils::querySingleRow(
                                "SELECT `formdir` FROM `forms` WHERE `form_id` = ? AND `formdir` = ? AND `encounter` = ? AND `pid` = ? AND `deleted` = 0",
                                [$form_id, $res[1], $form_encounter, $patientId]
                            );
                            // The column compares without case, so require the stored spelling.
                            // Otherwise a recased name would match the row but skip the
                            // LBF and procedure order checks below.
                            if (!is_array($ownedForm) || ($ownedForm['formdir'] ?? null) !== $res[1]) {
                                continue;
                            }
                            $formdir = $res[1];
                            // view_form.php checks the registry ACL, except for LBF layouts,
                            // which carry their own permission on the layout.
                            if (str_starts_with($formdir, 'LBF')) {
                                $lbfAco = QueryUtils::fetchSingleValue(
                                    "SELECT grp_aco_spec FROM layout_group_properties WHERE grp_form_id = ? AND grp_group_id = ''",
                                    'grp_aco_spec',
                                    [$formdir]
                                );
                                if (is_string($lbfAco) && $lbfAco !== '' && !AclMain::aclCheckAcoSpec($lbfAco)) {
                                    continue;
                                }
                            } elseif ($formdir !== 'newpatient' && !AclMain::aclCheckForm($formdir)) {
                                continue;
                            }
                            // A procedure order form name holds the procedure names and the order date.
                            if ($formdir === 'procedure_order' && !$auth_med) {
                                continue;
                            }
                            // Check the encounter stored on the owned form. mayOpenForm()
                            // treats form id 0 as a new form and would skip that encounter.
                            // Forms saved outside an encounter, such as portal questionnaires, use encounter 0.
                            // mayOpen() allows encounter 0, and refuses an encounter the user may not see.
                            if (!ctype_digit($form_encounter) || !(new EncounterSensitivityGuard())->mayOpen($patientId, (int) $form_encounter)) {
                                continue;
                            }
                            $formres = getFormNameByFormdirAndFormid($res[1], $form_id);
                            $dateres = getEncounterDateByEncounter($form_encounter);
                            $formId = getFormIdByFormdirAndFormid($res[1], $form_id);

                            echo $res[1] == 'newpatient'
                                ? "<div class='text encounter'>\n"
                                : "<div class='text encounter_form'>";
                            $storedName = $formres['form_name'] ?? null;
                            echo "<h4>" . text($formTitles->title($res[1], is_string($storedName) ? $storedName : null)) . "</h4>";
                            if (!empty($dateres['date'])) {
                            // show the encounter's date
                                echo "(" . text(oeFormatSDFT(strtotime((string) $dateres["date"]))) . ") ";
                            }
                            if ($res[1] == 'newpatient') {
                                // display the provider info
                                echo ' ' . xlt('Provider') . ': ' . text(getProviderName(getProviderIdOfEncounter($form_encounter)));
                            }

                            echo "<br />\n";

                            // call the report function for the form
                            ?>
                            <div name="search_div" id="search_div_<?php echo attr($form_id) ?>_<?php echo attr($res[1]) ?>" class="report_search_div class_<?php echo attr($res[1]); ?>">
                                <?php
                                if (!empty($res[1])) {
                                    $esign = $esignApi->createFormESign($formId, $res[1], $form_encounter);
                                    // A form counts as signed when it is signed, or locked by its encounter's signature.
                                    $onlySigned = OEGlobalsBag::getInstance()->getBoolean('esign_report_show_only_signed');
                                    $formRowId = filter_var($formId, FILTER_VALIDATE_INT);
                                    $formSigned = $onlySigned && is_int($formRowId)
                                        && $esignApi->isFormSignedForReport($formRowId, $res[1]);
                                    if (!$onlySigned || $formSigned) {
                                        $reportRenderer->renderReport($res[1], 'custom_report.php', $pid, $form_encounter, $N, $form_id, $res[1]);
                                    } else {
                                        echo "<h6>" . xlt("Not signed.") . "</h6>";
                                    }
                                    if ($esign->isLogViewable("report")) {
                                        $esign->renderLog();
                                    }
                                }
                                ?>

                            </div>
                            <?php

                            if ($res[1] == 'newpatient') {
                                // display billing info
                                $bres = sqlStatement(
                                    "SELECT b.date, b.code, b.code_text, b.modifier " .
                                    "FROM billing AS b, code_types AS ct WHERE " .
                                    "b.pid = ? AND " .
                                    "b.encounter = ? AND " .
                                    "b.activity = 1 AND " .
                                    "b.code_type = ct.ct_key AND " .
                                    "ct.ct_diag = 0 " .
                                    "ORDER BY b.date",
                                    [$pid, $form_encounter]
                                );
                                while ($brow = sqlFetchArray($bres)) {
                                    echo "<div class='font-weight-bold d-inline-block'>&nbsp;" . xlt('Procedure') . ": </div><div class='text d-inline-block'>" .
                                        text($brow['code']) . ":" . text($brow['modifier']) . " " . text($brow['code_text']) . "</div><br />\n";
                                }
                            }

                            print "</div>";
                        } // end auth-check for encounter forms
                    } // end if('issue_')... else...
                } // end if('include_')... else...
            } // end $ar loop

            if ($printable && !$PDF_OUTPUT) {// Patched out of pdf 04/20/2017 sjpadgett
                echo "<br /><br />" . xlt('Signature') . ": _______________________________<br />";
            }
            ?>

        </div> <!-- end of report_custom DIV -->
    </div>

    <?php
    if ($PDF_OUTPUT) {
        $content = getContent();
        $ptd = report_basename($pid);
        $fn = $ptd['base'] . ".pdf";
        $pdf->SetTitle(ucfirst((string) $ptd['fname']) . ' ' . $ptd['lname'] . ' ' . xl('Id') . ':' . $pid . ' ' . xl('Report'));
        $isit_utf8 = preg_match('//u', (string) $content); // quick check for invalid encoding
        if (!$isit_utf8) {
            if (function_exists('iconv')) { // if we can lets save the report
                $content = iconv("UTF-8", "UTF-8//IGNORE", (string) $content);
            } else { // no sense going on.
                $die_str = xlt("Failed UTF8 encoding check! Could not automatically fix.");
                die($die_str);
            }
        }

        try {
            $pdf->writeHTML($content); // convert html
        } catch (MpdfException $exception) {
            throw new HttpException(Response::HTTP_INTERNAL_SERVER_ERROR, 'Failed to render the patient report HTML into a PDF', $exception);
        }

        if ($PDF_FAX === 1) {
            $fax_pdf = $pdf->Output($fn, 'S');
            $tmp_file = OEGlobalsBag::getInstance()->getString('temporary_files_dir') . '/' . $fn; // is deleted in sendFax...
            file_put_contents($tmp_file, $fax_pdf);
            echo $tmp_file;
            return;
        }
        if ($archive instanceof ReportArchive) {
            $reportPdf = $pdf->Output($fn, 'S');
            if (!is_string($reportPdf)) {
                throw new HttpException(Response::HTTP_INTERNAL_SERVER_ERROR, 'Failed to render the patient report PDF for its archive');
            }
            $archive->add(basename($fn), $reportPdf);
            header('Content-Description: File Transfer');
            header('Content-Transfer-Encoding: binary');
            header('Expires: 0');
            header("Cache-control: private");
            header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
            header("Content-Type: application/zip; charset=utf-8");
            header("Content-Length: " . filesize($archive->path));
            header('Content-Disposition: attachment; filename="' . basename($fn, '.pdf') . '.zip"');

            ob_end_clean();
            readfile($archive->path);

            $archive->remove();
        } else {
            $pdf->Output($fn, OEGlobalsBag::getInstance()->get('pdf_output')); // D = Download, I = Inline
        }
        foreach ($tmp_files_remove as $tmp_file) {
            // Remove the tmp files that were created
            unlink($tmp_file);
        }
    } else {
        ?>
        <?php if (!$printable) { ?>
        <script src="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/interface/patient_file/report/custom_report.js?' . QueryString::build(['v' => $v_js_includes])); ?>"></script>
        <script>
            const searchBarHeight = document.querySelectorAll('.report_search_bar')[0].clientHeight;
            document.getElementById('backLink').style.marginTop = `${searchBarHeight}px`;
        </script>
        <?php } ?>

</body>
</html>
    <?php } ?>
