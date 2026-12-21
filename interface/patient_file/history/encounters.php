<?php

/**
 * Encounter list.
 *  rm: print button to print page & generate pdf; include patients name, id and dob on the page. issue #7270
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Roberto Vasquez <robertogagliotta@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2015 Roberto Vasquez <robertogagliotta@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018-2021 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");
$srcdir = \OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir();
require_once(__DIR__ . "/../../../custom/code_types.inc.php");
if (\OpenEMR\Core\OEGlobalsBag::getInstance()->getBoolean('enable_group_therapy')) {
    require_once($srcdir . "/group.inc.php");
}

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Billing\BillingManagerLink;
use OpenEMR\Billing\BillingUtilities;
use OpenEMR\Billing\InvoiceSummary;
use OpenEMR\Billing\RealTimeClaimStatus\ClaimStatusRepository;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Forms\FormLocator;
use OpenEMR\Common\Forms\FormReportRenderer;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Lists\IssueTypeRegistry;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FormService;
use OpenEMR\Services\Insurance\InsuranceLevel;
use OpenEMR\Services\Insurance\PoliciesOnDay;
use OpenEMR\Services\InsuranceService;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pid = $session->get('pid', 0);
$ISSUE_TYPES = IssueTypeRegistry::issueTypes();

// The including page provides $attendant_type and $therapy_group.
$attendant_type ??= 'pid';
$therapy_group ??= 0;

$is_group = $attendant_type == 'gid';

// Switching to another patient needs a CSRF token in the link.
$request = CurrentRequest::get();
$requestPid = $request->query->getInt('pid');
if ($requestPid > 0 && $requestPid !== PatientSessionUtil::getPid()) {
    PatientSessionUtil::requireCsrfForLinkSwitch($request, $requestPid);
    PatientSessionUtil::setPid($requestPid);
}
// "issue" parameter exists if we are being invoked by clicking an issue title
// in the left_nav menu.  Currently that is just for athletic teams.  In this
// case we only display encounters that are linked to the specified issue.
$issue = empty($_GET['issue']) ? 0 : 0 + $_GET['issue'];

 // maximum number of encounter entries to display on this page:
 // $N = 12;

 // Get the default encounter from Globals
 $default_encounter = OEGlobalsBag::getInstance()->get('default_encounter_view'); // '0'=clinical, '1' = billing

// Get relevant ACL info.
$auth_notes_a = AclMain::aclCheckCore('encounters', 'notes_a');
$auth_notes = AclMain::aclCheckCore('encounters', 'notes');
$auth_coding_a = AclMain::aclCheckCore('encounters', 'coding_a');
$auth_coding = AclMain::aclCheckCore('encounters', 'coding');
$auth_relaxed = AclMain::aclCheckCore('encounters', 'relaxed');
$auth_med = AclMain::aclCheckCore('patients', 'med');
$auth_demo = AclMain::aclCheckCore('patients', 'demo');
$glog_view_write = AclMain::aclCheckCore("groups", "glog", false, ['view', 'write']);
// Whoever may open the Billing Manager from the menu gets a link to it on each billed encounter.
$auth_billing_manager = AclMain::aclCheckCore('acct', 'eob', '', 'write') || AclMain::aclCheckCore('acct', 'bill', '', 'write');
// The same people may ask a payer for a billed encounter's claim status, once an X12 partner is set up for it.
$claim_status_enabled = $auth_billing_manager
    && (new ClaimStatusRepository(ServiceContainer::getCrypto()))->hasClaimStatusPartner();

// Perhaps the view choice should be saved as a session variable.
//
if (isset($_GET['billing'])) {
    $billing_view = empty($_GET['billing']) ? 0 : 1;
} else {
    $billing_view = ($default_encounter == 0) ? 0 : 1;
}

// form locator will cache form locations (so modules can extend)
// form report renderer will render the form reports
$logger = ServiceContainer::getLogger();
$formLocator = new FormLocator($logger);
$formReportRenderer = new FormReportRenderer($formLocator, $logger);

// Get Document List by Encounter ID
function getDocListByEncID($encounter, $raw_encounter_date, $pid): void
{
    global $auth_med;
    $ISSUE_TYPES = IssueTypeRegistry::issueTypes();

    $documents = getDocumentsByEncounter($pid, $encounter);
    if (!empty($documents) && count($documents) > 0) {
        foreach ($documents as $documentrow) {
            if ($auth_med) {
                $irow = sqlQuery("SELECT type, title, begdate FROM lists WHERE id = ? LIMIT 1", [$documentrow['list_id']]);
                if ($irow) {
                    $tcode = $irow['type'];
                    if ($ISSUE_TYPES[$tcode]) {
                        $tcode = $ISSUE_TYPES[$tcode][2];
                    }
                    echo text("$tcode: " . $irow['title']);
                }
            } else {
                echo "(" . xlt('No access') . ")";
            }

            // Get the notes for this document and display as title for the link.
            $queryString = "SELECT date,note FROM notes WHERE foreign_id = ? ORDER BY date";
            $noteResultSet = sqlStatement($queryString, [$documentrow['id']]);
            $note = '';
            while ($row = sqlFetchArray($noteResultSet)) {
                $note .= oeFormatShortDate(date('Y-m-d', strtotime((string) $row['date']))) . " : " . $row['note'] . "\n";
            }
            $docTitle = $note ?: xl("View document");

            $docHref = OEGlobalsBag::getInstance()->getWebRoot() . "/controller.php?document&view&patient_id=" . attr_url($pid) . "&doc_id=" . attr_url($documentrow['id']);
            echo "<div class='text docrow' id='" . attr($documentrow['id']) . "'data-toggle='tooltip' data-placement='top' title='" . attr($docTitle) . "'>\n";
            echo "<a href='$docHref' onclick='top.restoreSession()' >" . xlt('Document') . ": " . text($documentrow['document_name'])  . '-' . $documentrow['id'] . ' (' . text(xl_document_category($documentrow['name'])) . ')' . "</a>";
            echo "</div>";
        }
    }
}

// This is called to generate a line of output for a patient document.
//
function showDocument(&$drow): void
{
    global $auth_med;
    $ISSUE_TYPES = IssueTypeRegistry::issueTypes();

    $docdate = $drow['docdate'];

    // if doc is already tagged by encounter it already has its own row so return
    $doc_tagged_enc = $drow['encounter_id'];
    if ($doc_tagged_enc) {
        return;
    }

    echo "<tr class='text docrow' id='" . attr($drow['id']) . "'data-toggle='tooltip' data-placement='top' title='" . xla('View document') . "'>\n";

  // show date
    echo "<td>" . text(oeFormatShortDate($docdate)) . "</td>\n";

  // show associated issue, if any
    echo "<td>";
    if ($auth_med) {
        $irow = sqlQuery("SELECT type, title, begdate " .
        "FROM lists WHERE " .
        "id = ? " .
        "LIMIT 1", [$drow['list_id']]);
        if ($irow) {
              $tcode = $irow['type'];
            if ($ISSUE_TYPES[$tcode]) {
                $tcode = $ISSUE_TYPES[$tcode][2];
            }
              echo text("$tcode: " . $irow['title']);
        }
    } else {
        echo "(" . xlt('No access') . ")";
    }
    echo "</td>\n";

  // show document name and category
    echo "<td colspan='3'>" .
    text(xl('Document') . ": " . $drow['document_name'] . '-' . $drow['id'] . ' (' . xl_document_category($drow['name']) . ')') .
    "</td>\n";
    echo "<td colspan='5'>&nbsp;</td>\n";
    echo "</tr>\n";
}

function generatePageElement($start, $pagesize, $billing, $issue, $text): void
{
    if ($start < 0) {
        $start = 0;
    }
    $url = "encounters.php?pagestart=" . attr_url($start) . "&pagesize=" . attr_url($pagesize);
    $url .= "&billing=" . attr_url($billing);
    $url .= "&issue=" . attr_url($issue);

    echo "<a href='" . $url . "' onclick='top.restoreSession()'>" . $text . "</a>";
}

?>
<!DOCTYPE html>
<html>
<head>
<!-- Main style sheet comes after the page-specific stylesheet to facilitate overrides. -->
<?php if ($session->get('language_direction') == "rtl") { ?>
  <link rel="stylesheet" href="<?php echo OEGlobalsBag::getInstance()->getKernel()->getThemesRelative(); ?>/misc/rtl_encounters.css?v=<?php echo OEGlobalsBag::getInstance()->get('v_js_includes'); ?>" />
<?php } else { ?>
  <link rel="stylesheet" href="<?php echo OEGlobalsBag::getInstance()->getKernel()->getThemesRelative(); ?>/misc/encounters.css?v=<?php echo OEGlobalsBag::getInstance()->get('v_js_includes'); ?>" />
<?php } ?>
<!-- Not sure why we don't want this ui to be B.S responsive. -->
<?php Header::setupHeader(['no_textformat']); ?>

<script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot() ?>/library/js/ajtooltip.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>"></script>

<script>

$(function () {
   // print the history - as displayed
    top.printLogSetup(document.getElementById('printbutton'));
});

// open dialog to edit an invoice w/o opening encounter.
function editInvoice(e, id) {
    e.stopPropagation();
    const url = './../../billing/sl_eob_invoice.php?id=' + encodeURIComponent(id);
    dlgopen(url, '', 'modal-lg', 750, false, '', {
        onClosed: 'reload'
    });
}

//function toencounter(enc, datestr) {
function toencounter(rawdata) {
    var parts = rawdata.split("~");
    var enc = parts[0];
    var datestr = parts[1];

    top.restoreSession();
    parent.left_nav.setEncounter(datestr, enc, parent.encounterTabFromList(window.name));
    const params = new URLSearchParams({set_encounter: enc, csrf_token_form: top.csrf_token_js});
    parent.left_nav.loadFrame('enc2', parent.encounterTabFromList(window.name), 'patient_file/encounter/encounter_top.php?' + params);
}

function todocument(docid) {
  const params = new URLSearchParams({
    patient_id: <?php echo js_escape($pid); ?>,
    doc_id: docid
  });
  h = '<?php echo OEGlobalsBag::getInstance()->getWebRoot() ?>/controller.php?document&view&' + params;
  top.restoreSession();
  location.href = h;
}

 // Helper function to set the contents of a div.
function setDivContent(id, content) {
    $("#"+id).html(content);
}

function changePageSize() {
    billing = $(this).attr("billing");
    pagestart = $(this).attr("pagestart");
    issue = $(this).attr("issue");
    pagesize = $(this).val();
    top.restoreSession();
    const params = new URLSearchParams({
        billing: billing,
        issue: issue,
        pagesize: pagesize,
        pagestart: pagestart
    });
    window.location.href = "encounters.php?" + params;
}

window.onload = function() {
    $("#selPagesize").on("change", changePageSize);
}
</script>
</head>
<body>
<div class="container-fluid mt-3" id="encounters"> <!-- large outer DIV -->
    <?php
    if (!($auth_notes_a || $auth_notes || $auth_coding_a || $auth_coding || $auth_med || $auth_relaxed) || ($is_group && !$glog_view_write)) {
        echo "<body>\n<html>\n";
        echo "<p>(" . xlt('Encounters not authorized') . ")</p>\n";
        echo "</body>\n</html>\n";
        exit();
    }
    ?>
    <span class='title'>
        <?php
        if ($issue) {
            echo xlt('Past Encounters for') . ' ';
            // The title of the open patient's issue, for a user who may see issues of its type.
            // aclCheckIssue() allows a type it doesn't know, so the type must also be an active one.
            $issueRow = sqlQuery("SELECT title, type FROM lists WHERE id = ? AND pid = ?", [$issue, $pid]);
            $issueTitle = is_array($issueRow) ? ($issueRow['title'] ?? null) : null;
            $issueType = is_array($issueRow) ? ($issueRow['type'] ?? null) : null;
            if (
                is_string($issueTitle)
                && is_string($issueType)
                && isset($ISSUE_TYPES[$issueType])
                && AclMain::aclCheckIssue($issueType)
            ) {
                echo text($issueTitle);
            }
        } else {
            // There isn't documents for therapy group yet
            echo $attendant_type == 'pid' ? xlt('Visit History') : xlt('Past Therapy Group Encounters');
        }
        ?>
    </span>
    <?php
    // Setup the GET string to append when switching between billing and clinical views.
    $pagestart = 0;
    if (isset($_GET['pagesize'])) {
        $pagesize = $_GET['pagesize'];
    } else {
        $pagesize = OEGlobalsBag::getInstance()->get('encounter_page_size', 0);
    }
    $pagestart = $_GET['pagestart'] ?? 0;
    $getStringForPage = "&pagesize=" . attr_url($pagesize) . "&pagestart=" . attr_url($pagestart);

    ?>

    <?php if ($billing_view) { ?>
        <a href='encounters.php?billing=0&issue=<?php echo $issue . $getStringForPage; ?>' class="btn btn-small btn-info" onclick='top.restoreSession()' style='font-size: 11px'><?php echo xlt('To Clinical View'); ?></a>
    <?php } else { ?>
        <a href='encounters.php?billing=1&issue=<?php echo $issue . $getStringForPage; ?>' class="btn btn-small btn-info" onclick='top.restoreSession()' style='font-size: 11px'><?php echo xlt('To Billing View'); ?></a>
    <?php } ?>
    &nbsp; &nbsp;
     <a  href='#' id='printbutton' class='btn btn-secondary btn-print'>  <?php echo xlt('Print page'); ?>   </a>

    <span class="float-right">
        <?php echo xlt('Results per page'); ?>:
        <select class="form-control" id="selPagesize" billing="<?php echo attr($billing_view); ?>" issue="<?php echo attr($issue); ?>" pagestart="<?php echo attr($pagestart); ?>" >
            <?php
            $pagesizes = [5, 10, 15, 20, 25, 50, 0];
            for ($idx = 0, $idxMax = count($pagesizes); $idx < $idxMax; $idx++) {
                echo "<option value='" . attr($pagesizes[$idx]) . "'";
                if ($pagesize == $pagesizes[$idx]) {
                    echo " selected='true'>";
                } else {
                    echo ">";
                }
                if ($pagesizes[$idx] == 0) {
                    echo xlt('ALL');
                } else {
                    echo text($pagesizes[$idx]);
                }
                echo "</option>";
            }
            ?>
        </select>
    </span>

    <br />
    <span class="heading" >
    <?php
    if ($attendant_type == 'pid') {
  // RM put patienes name, id and dob at top of the history -->
        $name =  getPatientNameFirstLast($pid);
        $dob =  text(oeFormatShortDate(getPatientData($pid, "DOB")['DOB']));
         $external_id = getPatientData($pid, "pubpid")['pubpid'];
        echo text($name) . " (" . text($external_id) . ")" .  "&nbsp;  &nbsp; DOB: " . $dob ;
    }
    ?>
    </span>

    <div class="table-responsive">
        <table class="table table-hover jumbotron py-4 mt-3">
            <thead>
                <tr class='text'>
                    <th scope="col"><?php echo xlt('Date'); ?></th>

                    <?php if ($billing_view) { ?>
                        <th class='billing_note' scope="col"><?php echo xlt('Billing Note'); ?></th>
                    <?php } else { ?>
                        <?php if ($attendant_type == 'pid' && !$issue) { // only for patient encounter and if listing for multiple issues?>
                            <th scope="col"><?php echo xlt('Issue'); ?></th>
                        <?php } ?>
                            <th scope="col"><?php echo xlt('Reason/Form'); ?></th>
                        <?php if ($attendant_type == 'pid') { ?>
                            <th scope="col"><?php echo xlt('Provider');    ?></th>
                        <?php } else { ?>
                            <th scope="col"><?php echo xlt('Counselors');    ?></th>
                        <?php } ?>
                    <?php } ?>

                    <?php if ($billing_view) { ?>
                    <th scope="col"><?php echo xlt('Code'); ?></th>
                    <th class='text-right' scope="col"><?php echo xlt('Chg'); ?></th>
                    <th class='text-right' scope="col"><?php echo xlt('Paid'); ?></th>
                    <th class='text-right' scope="col"><?php echo xlt('Adj'); ?></th>
                    <th class='text-right' scope="col"><?php echo xlt('Bal'); ?></th>
                    <?php } elseif ($attendant_type == 'pid') { ?>
                    <th colspan='5' scope="col"><?php echo (OEGlobalsBag::getInstance()->getInt('phone_country_code') === 1) ? xlt('Billing') : xlt('Coding'); ?></th>
                    <?php } ?>

                    <?php if ($attendant_type == 'pid' && !OEGlobalsBag::getInstance()->get('ippf_specific')) { ?>
                    <th scope="col">&nbsp;<?php echo (OEGlobalsBag::getInstance()->get('weight_loss_clinic')) ? xlt('Payment') : xlt('Insurance'); ?></th>
                    <?php } ?>

                    <?php if (OEGlobalsBag::getInstance()->getBoolean('enable_group_therapy') && !$billing_view && $therapy_group == 0) { ?>
                        <th scope="col"><?php echo xlt('Encounter type'); ?></th>
                    <?php }?>

                    <?php if (OEGlobalsBag::getInstance()->getBoolean('enable_follow_up_encounters')) { ?>
                        <th scope="col"></th>
                    <?php }?>

                    <?php if (OEGlobalsBag::getInstance()->getBoolean('enable_group_therapy') && !$billing_view && $therapy_group == 0) { ?>
                        <th scope="col"><?php echo xlt('Group name'); ?></th>
                    <?php }?>

                    <?php if (OEGlobalsBag::getInstance()->getBoolean('enable_follow_up_encounters')) { ?>
                        <th scope="col"></th>
                    <?php }?>
                </tr>
            </thead>

            <?php
            $drow = false;
            $dres = false;
            if (!$billing_view) {
            // Query the documents for this patient.  If this list is issue-specific
            // then also limit the query to documents that are linked to the issue.
                $queryarr = [$pid];
                $query = "SELECT d.id, d.type, d.url, d.name as document_name, d.docdate, d.list_id, d.encounter_id, c.name " .
                "FROM documents AS d, categories_to_documents AS cd, categories AS c WHERE " .
                "d.foreign_id = ? AND cd.document_id = d.id AND c.id = cd.category_id ";
                if ($issue) {
                    $query .= "AND d.list_id = ? ";
                    $queryarr[] = $issue;
                }
                $query .= "ORDER BY d.docdate DESC, d.id DESC";
                $dres = sqlStatement($query, $queryarr);
                $drow = sqlFetchArray($dres);
            }

            $numRes = 0;

            $sqlBindArray = [];
            if ($attendant_type == 'pid') {
                $from = "FROM form_encounter AS fe " .
                    "JOIN forms AS f ON f.pid = fe.pid AND f.encounter = fe.encounter AND " .
                    "f.formdir = 'newpatient' AND f.deleted = 0 ";
            } else {
                $from = "FROM form_groups_encounter AS fe " .
                    "JOIN forms AS f ON f.therapy_group_id = fe.group_id AND f.encounter = fe.encounter AND " .
                    "f.formdir = 'newGroupEncounter' AND f.deleted = 0 ";
            }

            if ($issue) {
                $from .= "JOIN issue_encounter AS ie ON ie.pid = ? AND " .
                "ie.list_id = ? AND ie.encounter = fe.encounter ";
                array_push($sqlBindArray, $pid, $issue);
            }
            if ($attendant_type == 'pid') {
                $from .= "LEFT JOIN users AS u ON u.id = fe.provider_id WHERE fe.pid = ? ";
                $sqlBindArray[] = $pid;
            } else {
                $from .= "LEFT JOIN users AS u ON u.id = fe.provider_id WHERE fe.group_id = ? ";
                $sqlBindArray[] = $session->get('therapy_group');
            }

            $query = "SELECT fe.*, f.user, u.fname, u.mname, u.lname " . $from .
                    "ORDER BY fe.date DESC, fe.id DESC";

            $countQuery = "SELECT COUNT(*) as c " . $from;

            $countRes = sqlStatement($countQuery, $sqlBindArray);
            $count = sqlFetchArray($countRes);
            $numRes += $count['c'];


            if ($pagesize > 0) {
                $query .= " LIMIT ? OFFSET ?";
                $sqlBindArray[] = (is_numeric($pagesize) ? (int) $pagesize : 0);
                $sqlBindArray[] = (is_numeric($pagestart) ? (int) $pagestart : 0);
            }
            $upper  = $pagestart + $pagesize;
            if (($upper > $numRes) || ($pagesize == 0)) {
                $upper = $numRes;
            }


            if (($pagesize > 0) && ($pagestart > 0)) {
                generatePageElement($pagestart - $pagesize, $pagesize, $billing_view, $issue, "&lArr;" . htmlspecialchars(xl("Prev"), ENT_NOQUOTES) . " ");
            }
            echo (($pagesize > 0) ? ($pagestart + 1) : "1") . "-" . $upper . " " . htmlspecialchars(xl('of'), ENT_NOQUOTES) . " " . $numRes;

            if (($pagesize > 0) && ($pagestart + $pagesize <= $numRes)) {
                generatePageElement($pagestart + $pagesize, $pagesize, $billing_view, $issue, " " . htmlspecialchars(xl("Next"), ENT_NOQUOTES) . "&rArr;");
            }


            $res4 = sqlStatement($query, $sqlBindArray);
            // Reads each visit's policies in force; one service for the whole list.
            $insuranceService = new InsuranceService();


            while ($result4 = sqlFetchArray($res4)) {
                    // $href = "javascript:window.toencounter(" . $result4['encounter'] . ")";
                    $reason_string = "";
                    $auth_sensitivity = true;

                    $raw_encounter_date = date("Y-m-d", strtotime((string) $result4["date"]));
                    $encounter_date = date("D F jS", strtotime((string) $result4["date"]));

                    // fetch acl for given pc_catid
                    $postCalendarCategoryACO = AclMain::fetchPostCalendarCategoryACO($result4['pc_catid']);
                if ($postCalendarCategoryACO) {
                    $postCalendarCategoryACO = explode('|', (string) $postCalendarCategoryACO);
                    $authPostCalendarCategory = AclMain::aclCheckCore($postCalendarCategoryACO[0], $postCalendarCategoryACO[1]);
                } else { // if no aco is set for category
                    $authPostCalendarCategory = true;
                }

                if (!empty($result4["reason"])) {
                    $reason_string .= text($result4["reason"]) . "<br />\n";
                }

                    // else
                    //   $reason_string = "(No access)";

                if ($result4['sensitivity']) {
                    $auth_sensitivity = AclMain::aclCheckCore('sensitivities', $result4['sensitivity']);
                    if (!$auth_sensitivity || !$authPostCalendarCategory) {
                        $reason_string = "(" . xlt("No access") . ")";
                    }
                }

                    // This generates document lines as appropriate for the date order.
                while ($drow && $raw_encounter_date && $drow['docdate'] > $raw_encounter_date) {
                         showDocument($drow);
                    $drow = sqlFetchArray($dres);
                }

                    // Fetch all forms for this encounter, if the user is authorized to see
                    // this encounter's notes and this is the clinical view.
                    $encarr = [];
                    $encounter_rows = 1;
                if (
                    !$billing_view && $auth_sensitivity && $authPostCalendarCategory &&
                        ($auth_notes_a || ($auth_notes && $result4['user'] == $session->get('authUser')))
                ) {
                    $attendant_id = $attendant_type == 'pid' ? $pid : $therapy_group;
                    $encarr = (new FormService())->getFormByEncounter($attendant_id, $result4['encounter'], "formdir, user, form_name, form_id, deleted");
                    $encounter_rows = count($encarr);
                }

                    $rawdata = $result4['encounter'] . "~" . oeFormatShortDate($raw_encounter_date);
                    echo "<tr class='encrow text' id='" . attr($rawdata) . "'>\n";

                    // show encounter date
                    echo "<td class='align-top' data-toggle='tooltip' data-placement='top' title='" . attr(xl('View encounter') . ' ' . $pid . "." . $result4['encounter']) . "'>" . text(oeFormatShortDate($raw_encounter_date)) . "</td>\n";

                if ($billing_view) {
                    // Show billing note that you can click on to edit.
                    $feid = $result4['id'] ?: 0; // form_encounter id
                    echo "<td class='align-top'>";
                    echo "<div id='note_" . attr($feid) . "'>";
                    echo "<div id='" . attr($feid) . "'data-toggle='tooltip' data-placement='top' title='" . xla('Click to edit') . "' class='text billing_note_text border-0'>";
                    echo $result4['billing_note'] ? nl2br(text($result4['billing_note'])) : '<button type="button" class="btn btn-primary btn-add btn-sm">' . xlt('Add') . '</button>';
                    echo "</div>";
                    echo "</div>";
                    echo "</td>\n";

                    //  *************** end billing view *********************
                } else {
                    if ($attendant_type == 'pid' && !$issue) { // only for patient encounter and if listing for multiple issues
                        // show issues for this encounter
                        echo "<td>";
                        if ($auth_med && $auth_sensitivity && $authPostCalendarCategory) {
                            $ires = sqlStatement("SELECT lists.type, lists.title, lists.begdate " .
                                                "FROM issue_encounter, lists WHERE " .
                                                "issue_encounter.pid = ? AND " .
                                                "issue_encounter.encounter = ? AND " .
                                                "lists.id = issue_encounter.list_id " .
                                                "ORDER BY lists.type, lists.begdate", [$pid,$result4['encounter']]);
                            for ($i = 0; $irow = sqlFetchArray($ires); ++$i) {
                                if ($i > 0) {
                                    echo "<br />";
                                }
                                $tcode = $irow['type'];
                                if ($ISSUE_TYPES[$tcode]) {
                                    $tcode = $ISSUE_TYPES[$tcode][2];
                                }
                                    echo text("$tcode: " . $irow['title']);
                            }
                        } else {
                            echo "(" . xlt('No access') . ")";
                        }
                        echo "</td>\n";
                    } // end if (!$issue)

                    // show encounter reason/title
                    echo "<td>" . $reason_string;

                    // Display the documents tagged to this encounter
                    getDocListByEncID($result4['encounter'], $raw_encounter_date, $pid);

                    echo "<div class='pl-2'>";

                    // Now show a line for each encounter form, if the user is authorized to
                    // see this encounter's notes.

                    foreach ($encarr as $enc) {
                        if ($enc['formdir'] == 'newpatient' || $enc['formdir'] == 'newGroupEncounter') {
                            continue;
                        }

                        // skip forms whose 'deleted' flag is set to 1 --JRM--
                        if ($enc['deleted'] == 1) {
                            continue;
                        }

                        // Skip forms that we are not authorized to see. --JRM--
                        // pardon the wonky logic
                        $formdir = $enc['formdir'];
                        if (
                            ($auth_notes_a) ||
                            ($auth_notes && $enc['user'] == $session->get('authUser')) ||
                            ($auth_relaxed && ($formdir == 'sports_fitness' || $formdir == 'podiatry'))
                        ) {
                        } else {
                            continue;
                        }

                        // Show the form name.  In addition, for the specific-issue case show
                        // the data collected by the form (this used to be a huge tooltip
                        // but we did away with that).
                        //
                        $formdir = $enc['formdir'];
                        if ($issue) {
                            // note per comments this is only used for athletic teams..
                            echo text(xl_form_title($enc['form_name']));
                            echo "<br />";
                            echo "<div class='encreport pl-2'>";
                            // render out the form, whether its LBF or a standard file.
                            $formReportRenderer->renderReport(
                                $formdir,
                                "encounters.php",
                                $pid,
                                $result4['encounter'],
                                2,
                                $enc['form_id']
                            );
                            echo "</div>";
                        } else {
                            $formDiv = "<div ";
                            $formDir = attr($formdir);
                            $formEnc = attr($result4['encounter']);
                            $formId = attr($enc['form_id']);
                            $formPid = attr($pid);
                            if (hasFormPermission($enc['formdir'])) {
                                $formDiv .= "data-toggle='PopOverReport' data-formpid='$formPid' data-formdir='$formDir' data-formenc='$formEnc' data-formid='$formId' ";
                            }
                            $formDiv .= "data-original-title='" . text(xl_form_title($enc['form_name'])) . " <i>" . xla("Click or change focus to dismiss") . "</i>'>";
                            $formDiv .= text(xl_form_title($enc['form_name']));
                            $formDiv .= "</div>";
                            echo $formDiv;
                        }
                    } // end encounter Forms loop

                    echo "</div>";
                    echo "</td>\n";

                    if ($attendant_type == 'pid') {
                        // show user (Provider) for the encounter
                        $provname = 'Unknown';
                        if (!empty($result4['lname']) || !empty($result4['fname'])) {
                            $provname = $result4['lname'];
                            if (!empty($result4['fname']) || !empty($result4['mname'])) {
                                $provname .= ', ' . $result4['fname'] . ' ' . $result4['mname'];
                            }
                        }
                        echo "<td>" . text($provname) . "</td>\n";

                        // for therapy group view
                    } else {
                        $counselors = '';
                        foreach (explode(',', (string) $result4['counselors']) as $userId) {
                            $counselors .= getUserNameById($userId) . ', ';
                        }
                        $counselors = rtrim($counselors, ", ");
                        echo "<td>" . text($counselors) . "</td>\n";
                    }
                } // end not billing view

                    // this is where we print out the text of the billing that occurred on this encounter
                    $thisauth = $auth_coding_a;
                if (!$thisauth && $auth_coding) {
                    if ($result4['user'] == $session->get('authUser')) {
                        $thisauth = $auth_coding;
                    }
                }
                    $coded = "";
                    $arid = 0;
                if ($thisauth && $auth_sensitivity && $authPostCalendarCategory) {
                    $binfo = ['', '', '', '', ''];
                    if ($subresult2 = BillingUtilities::getBillingByEncounter($pid, $result4['encounter'], "code_type, code, modifier, code_text, fee")) {
                        // Get A/R info, if available, for this encounter.
                        $arinvoice = [];
                        $arlinkbeg = "";
                        $arlinkend = "";
                        if ($billing_view) {
                                $tmp = sqlQuery("SELECT id FROM form_encounter WHERE " .
                                            "pid = ? AND encounter = ?", [$pid, $result4['encounter']]);
                                $arid = (int) $tmp['id'];
                            if ($arid) {
                                $arinvoice = InvoiceSummary::arGetInvoiceSummary($pid, $result4['encounter'], true);
                                $arlinkbeg = "<a onclick='editInvoice(event, " . attr_js($arid) . ")" . "'" . " class='text' style='color:#00cc00'>";
                                $arlinkend = "</a>";
                            }
                        }

                        // Throw in product sales.
                        $query = "SELECT s.drug_id, s.fee, d.name " .
                        "FROM drug_sales AS s " .
                        "LEFT JOIN drugs AS d ON d.drug_id = s.drug_id " .
                        "WHERE s.pid = ? AND s.encounter = ? " .
                        "ORDER BY s.sale_id";
                        $sres = sqlStatement($query, [$pid,$result4['encounter']]);
                        while ($srow = sqlFetchArray($sres)) {
                            $subresult2[] = ['code_type' => 'PROD',
                            'code' => 'PROD:' . $srow['drug_id'], 'modifier' => '',
                            'code_text' => $srow['name'], 'fee' => $srow['fee']];
                        }

                        // This creates 5 columns of billing information:
                        // billing code, charges, payments, adjustments, balance.
                        foreach ($subresult2 as $iter2) {
                            // Next 2 lines were to skip diagnoses, but that seems unpopular.
                            // if ($iter2['code_type'] != 'COPAY' &&
                            //   !$code_types[$iter2['code_type']]['fee']) continue;
                            $title = $iter2['code_text'];
                            $codekey = $iter2['code'];
                            $codekeydisp = $iter2['code_type'] . " - " . $iter2['code'];
                            if ($iter2['code_type'] == 'COPAY') {
                                $codekey = 'CO-PAY';
                                $codekeydisp = xl('CO-PAY');
                            }
                            if ($iter2['modifier']) {
                                $codekey .= ':' . $iter2['modifier'];
                                $codekeydisp .= ':' . $iter2['modifier'];
                            }

                            if ($binfo[0]) {
                                $binfo[0] .= '<br />';
                            }
                            if ($issue && !$billing_view) {
                            // Single issue clinical view: show code description after the code.
                                $binfo[0] .= $arlinkbeg . text($codekeydisp) . " " . text($title) . $arlinkend;
                            } else {
                            // Otherwise offer the description as a tooltip.
                                $binfo[0] .= "<span data-toggle='tooltip' data-placement='top' title='" . attr($title) . "'>" . $arlinkbeg . text($codekeydisp) . $arlinkend . "</span>";
                            }
                            if ($billing_view) {
                                if ($binfo[1]) {
                                    for ($i = 1; $i < 5; ++$i) {
                                        $binfo[$i] .= '<br />';
                                    }
                                }
                                if (empty($arinvoice[$codekey])) {
                                    // If no invoice, show the fee.
                                    if ($arlinkbeg) {
                                        $binfo[1] .= '&nbsp;';
                                    } else {
                                        $binfo[1] .= text(oeFormatMoney($iter2['fee']));
                                    }

                                    for ($i = 2; $i < 5; ++$i) {
                                        $binfo[$i] .= '&nbsp;';
                                    }
                                } else {
                                    $binfo[1] .= text(oeFormatMoney($arinvoice[$codekey]['chg'] + ($arinvoice[$codekey]['adj'] ?? null)));
                                    $binfo[2] .= text(oeFormatMoney($arinvoice[$codekey]['chg'] - $arinvoice[$codekey]['bal']));
                                    $binfo[3] .= text(oeFormatMoney($arinvoice[$codekey]['adj'] ?? null));
                                    $binfo[4] .= text(oeFormatMoney($arinvoice[$codekey]['bal']));
                                    unset($arinvoice[$codekey]);
                                }
                            }
                        } // end foreach

                        // Pick up any remaining unmatched invoice items from the accounting
                        // system.  Display them in red, as they should be unusual.
                        // Except copays aren't unusual but displaying them in red
                        // helps billers spot them quickly :)
                        foreach ($arinvoice as $codekey => $val) {
                            if ($binfo[0]) {
                                for ($i = 0; $i < 5; ++$i) {
                                    $binfo[$i] .= '<br />';
                                }
                            }
                            for ($i = 0; $i < 5; ++$i) {
                                $binfo[$i] .= "<p class='text-danger'>";
                            }
                            $binfo[0] .= text($codekey);
                            $binfo[1] .= text(oeFormatMoney($val['chg'] + $val['adj']));
                            $binfo[2] .= text(oeFormatMoney($val['chg'] - $val['bal']));
                            $binfo[3] .= text(oeFormatMoney($val['adj']));
                            $binfo[4] .= text(oeFormatMoney($val['bal']));
                            for ($i = 0; $i < 5; ++$i) {
                                $binfo[$i] .= "</font>";
                            }
                        }

                        // A way to this encounter in the Billing Manager without clearing
                        // its opening criteria and searching for the encounter by hand.
                        // The click opens the Billing Manager tab and stops there, so the
                        // row does not also open the encounter.
                        if ($auth_billing_manager && is_numeric($result4['encounter'])) {
                            $billingManagerTab = attr_js(BillingManagerLink::TAB);
                            $binfo[0] .= "<br /><a href='#' class='billing-manager-link small' data-url='" .
                                attr(BillingManagerLink::forEncounter((int) $result4['encounter'], xl('Encounter'))) .
                                "' onclick='event.preventDefault(); event.stopPropagation(); top.restoreSession(); " .
                                "parent.left_nav.loadFrame(" . $billingManagerTab . ", " . $billingManagerTab . ", this.dataset.url);'>" .
                                xlt('Billing Manager') . "</a>";
                        }
                        // Asks the payer for the claim status in a dialog, without opening the encounter.
                        if ($claim_status_enabled && is_numeric($result4['encounter'])) {
                            $binfo[0] .= "<br /><a href='#' class='claim-status-link small' data-encounter='" .
                                attr((string) (int) $result4['encounter']) . "' data-title='" . xla('Claim Status') .
                                "' onclick='event.preventDefault(); event.stopPropagation(); top.restoreSession(); " .
                                "dlgopen(\"../../billing/claim_status.php?\" + new URLSearchParams({encounter: this.dataset.encounter, " .
                                "csrf_token_form: top.csrf_token_js}), \"\", \"modal-lg\", 450, false, this.dataset.title);'>" .
                                xlt('Claim Status') . "</a>";
                        }
                    } // end if there is billing

                    echo "<td class='text'>" . $binfo[0] . "</td>\n";
                    for ($i = 1; $i < 5; ++$i) {
                        echo "<td class='text-right'>" . $binfo[$i] . "</td>\n";
                    }
                } /* end if authorized */ else {
                    echo "<td class='text align-top' colspan='5' rowspan='" . attr($encounter_rows) . "'>(" . xlt("No access") . ")</td>\n";
                }

                    // show insurance
                if ($attendant_type == 'pid' && !OEGlobalsBag::getInstance()->get('ippf_specific')) {
                    $insured = oeFormatShortDate($raw_encounter_date);
                    if ($auth_demo) {
                        $responsible = -1;
                        if ($arid) {
                                $responsible = InvoiceSummary::arResponsibleParty($pid, $result4['encounter']);
                        }
                        // The policies in force on the visit date.
                        $policies = PoliciesOnDay::read($insuranceService, $pid, $raw_encounter_date);
                        $primaryName = $policies->companyName(InsuranceLevel::Primary);
                        if ($primaryName !== '') {
                            $style = $responsible == 1 ? " style='color: var(--danger)'" : "";
                            $insured = "<span class='text'$style>&nbsp;" . xlt('Primary') . ": " .
                                text($primaryName) . "</span><br />\n";
                        } else {
                            $insured = "<span class='text'>&nbsp;" . xlt('Primary') . ": </span><br />\n";
                        }
                        $secondaryName = $policies->companyName(InsuranceLevel::Secondary);
                        if ($secondaryName !== '') {
                            $style = $responsible == 2 ? " style='color: var(--danger)'" : "";
                            $insured .= "<span class='text'$style>&nbsp;" . xlt('Secondary') . ": " .
                                text($secondaryName) . "</span><br />\n";
                        }
                        $tertiaryName = $policies->companyName(InsuranceLevel::Tertiary);
                        if ($policies->has(InsuranceLevel::Secondary) && $tertiaryName !== '') {
                            $style = $responsible == 3 ? " style='color: var(--danger)'" : "";
                            $insured .= "<span class='text'$style>&nbsp;" . xlt('Tertiary') . ": " .
                                text($tertiaryName) . "</span><br />\n";
                        }
                        if ($responsible == 0) {
                            $insured .= "<span class='text' style='color: var(--danger)'>&nbsp;" . xlt('Patient') .
                                "</span><br />\n";
                        }
                    } else {
                        $insured = " (" . xlt("No access") . ")";
                    }

                    echo "<td>" . $insured . "</td>\n";
                }

                $encounter_type = [];
                if (OEGlobalsBag::getInstance()->getBoolean('enable_group_therapy') && !$billing_view && $therapy_group == 0) {
                    $encounter_type = sqlQuery("SELECT pc_catname, pc_cattype FROM openemr_postcalendar_categories where pc_catid = ?", [$result4['pc_catid']]);
                    echo "<td>" . xlt($encounter_type['pc_catname']) . "</td>\n";
                }

                if (OEGlobalsBag::getInstance()->getBoolean('enable_follow_up_encounters')) {
                    $symbol = ( !empty($result4['parent_encounter_id']) ) ? '<span class="fa fa-fw fa-undo p-1"></span>' : null;

                    echo "<td> " . $symbol . " </td>\n";
                }

                if (OEGlobalsBag::getInstance()->getBoolean('enable_group_therapy') && !$billing_view && $therapy_group == 0) {
                    $group_name = (($encounter_type['pc_cattype'] ?? null) == 3 && is_numeric($result4['external_id'])) ? getGroup($result4['external_id'])['group_name']  : "";
                    echo "<td>" . text($group_name) . "</td>\n";
                }


                if (OEGlobalsBag::getInstance()->getBoolean('enable_follow_up_encounters')) {
                    $encounterId = ( !empty($result4['parent_encounter_id']) ) ? $result4['parent_encounter_id'] : $result4['id'];
                    echo "<td> <div style='z-index: 9999'>  <a href='#' class='btn btn-sm btn-primary' onclick='createFollowUpEncounter(event," . attr_js($encounterId) . ")'><span>" . xlt('Create follow-up encounter') . "</span></a> </div></td>\n";
                }

                    echo "</tr>\n";
            } // end while

            // Dump remaining document lines if count not exceeded.
            while ($drow) {
                showDocument($drow);
                $drow = sqlFetchArray($dres);
            }
            ?>

        </table>
    </div>

</div> <!-- end 'encounters' large outer DIV -->

<script>
// jQuery stuff to make the page a little easier to use
function createFollowUpEncounter(event, encId){
    event.stopPropagation();
    var data = {
        encounterId: encId,
        mode: 'follow_up_encounter'
    };
    top.window.parent.newEncounter(data);
}

$(function () {
    $(".encrow").on("mouseover", function() { $(this).toggleClass("highlight"); });
    $(".encrow").on("mouseout", function() { $(this).toggleClass("highlight"); });
    $(".encrow").on("click", function() { toencounter(this.id); });

    $(".docrow").on("mouseover", function() { $(this).toggleClass("highlight"); });
    $(".docrow").on("mouseout", function() { $(this).toggleClass("highlight"); });
    $(".docrow").on("click", function() { todocument(this.id); });

    $(".billing_note_text").on("mouseover", function() { $(this).toggleClass("billing_note_text_highlight"); });
    $(".billing_note_text").on("mouseout", function() { $(this).toggleClass("billing_note_text_highlight"); });
    $(".billing_note_text").on("click", function(evt) {
        evt.stopPropagation();
        const url = 'edit_billnote.php?feid=' + encodeURIComponent(this.id);
        dlgopen(url, '', 'modal-sm', 350, false, '', {
            onClosed: 'reload',
        });
    });
    $(".billing_note_text").each(function () {
        const noteEl = this;
        const $note = $(this);
        if ($note.find('button.btn-add').length) return; // empty-note cell renders the Add button

        $note.addClass('billing_note_clamp');
        // Only offer a toggle if clamping actually hid something
        if (noteEl.scrollHeight > noteEl.clientHeight + 2) {
            $('<button type="button" class="btn btn-link btn-sm p-0 note-expand-toggle"></button>')
                .text(<?php echo xlj('More'); ?>)
                .insertAfter($note)
                .on('click', function (evt) {
                    evt.stopPropagation(); // don't trigger row/encounter click
                    $note.toggleClass('billing_note_clamp');
                    $(this).text($note.hasClass('billing_note_clamp')
                        ? <?php echo xlj('More'); ?>
                        : <?php echo xlj('Less'); ?>);
                });
        }
    });
});

$(function () {
    $('[data-toggle="tooltip"]').tooltip();
    // Report tooltip where popover will stay open for 30 seconds
    // or mouse leaves popover or user clicks anywhere in popover.
    $('body').popover({
        sanitize: false,
        title: function () {
            return this.innerHTML;
        },
        content: function () {
            let el = this;
            if (typeof el.dataset == 'undefined') {
                return xl("Report Unavailable");
            }
            const params = new URLSearchParams({
                csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>,
                encid: el.dataset.formenc,
                formid: el.dataset.formid,
                formname: el.dataset.formdir,
                ptid: el.dataset.formpid
            });
            let url = "encounters_ajax.php?" + params;
            let fetchedReport;
            $.ajax({
                url: url,
                method: "GET",
                async: false,
                beforeSend: top.restoreSession,
                success: function (report) {
                    fetchedReport = report;
                }
            });
            return fetchedReport;
        },
        selector: '[data-toggle="PopOverReport"]',
        boundary: "window",
        animation: false,
        placement: "auto",
        trigger: "hover focus",
        html: true,
        delay: {"show": 300, "hide": 30000},
        template: '<div class="container"><div class="popover" style="max-width:fit-content;max-height:fit-content;" role="tooltip"><div class="arrow"></div><h3 class="popover-header bg-dark text-light"></h3><div class="popover-body bg-light text-dark"></div></div></div>'
    });
    // Report tooltip where popover will stay open for 30 seconds
    // or mouse leaves popover or user clicks anywhere in popover.
    // this will allow user to enter popover report view and scroll if report
    // height is overflowed. Popover will either close when mouse leaves view
    // or user clicks anywhere in view.
    $('[data-toggle="PopOverReport"]').on('show.bs.popover', function () {
        let elements = $('[aria-describedby^="popover"]');
        let thisOne = this.dataset.formid;
        let thisTitle = this.dataset.formdir;
        for (i = 0; i < elements.length; ++i) {
            if (thisOne === elements[i].dataset.formid && thisTitle === elements[i].dataset.formdir) {
                continue;
            }
            $(elements[i]).popover('hide');
        }
    });

    $('[data-toggle="PopOverReport"]').on('shown.bs.popover', function () {

        // set event listeners
        $('.popover').click(function (e) {
            $('[data-toggle="PopOverReport"]').popover('hide');
        }).mouseleave(function (e) {
            timeoutObj = setTimeout(function () {
                $('[data-toggle="PopOverReport"]').popover('hide');
            }, 100);
        });
    });
});
</script>
</body>
</html>
