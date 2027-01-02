<?php

/**
 * LBF form.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com> contributed the header and footer only
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2009-2019 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");
require_once("$srcdir/options.inc.php");

use Mpdf\Mpdf;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Billing\FeeSheetHtml;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Layouts\LayoutsUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Pdf\ConfigMpdf;

$session = SessionWrapperFactory::getInstance()->getActiveSession();

// Font size in points for table cell data.
$FONTSIZE = 9;

// The form name is passed to us as a GET parameter.
$formname = InputString::of(CurrentRequest::get()->query, 'formname') ?? '';
$rawFormId = $_REQUEST['formid'] ?? 0;
$formid = is_scalar($rawFormId) ? intval($rawFormId) : 0;
$rawVisitId = $_REQUEST['visitid'] ?? 0;
$visitid = is_scalar($rawVisitId) ? intval($rawVisitId) : 0;

// A saved form is authorized from its own row. The address bar's patient id is not used,
// and this request does not change the session chart.
if ($formid > 0) {
    $formOwner = QueryUtils::querySingleRow(
        "SELECT pid, encounter, formdir, therapy_group_id FROM forms WHERE form_id = ? AND (formdir LIKE 'LBF%' OR formdir = 'HIS') AND deleted = 0",
        [$formid]
    );
    $ownerPid = is_array($formOwner) ? \OpenEMR\Services\LBF\Values::asInt($formOwner['pid'] ?? 0) : 0;
    $ownerEncounter = is_array($formOwner) ? \OpenEMR\Services\LBF\Values::asInt($formOwner['encounter'] ?? 0) : 0;
    $ownerGroup = is_array($formOwner) ? \OpenEMR\Services\LBF\Values::asInt($formOwner['therapy_group_id'] ?? 0) : 0;
    $groupOwned = is_array($formOwner) && $ownerPid <= 0 && $ownerGroup > 0 && $ownerEncounter > 0;
    $reader = new \OpenEMR\Services\LBF\LbfReader();
    $layoutAllowed = true;
    if (is_array($formOwner) && !AclMain::aclCheckCore('admin', 'super')) {
        $layoutSpec = (new \OpenEMR\Services\LBF\LayoutCatalog())->acoSpec(\OpenEMR\Services\LBF\Values::asString($formOwner['formdir'] ?? ''));
        if ($layoutSpec !== '') {
            $layoutRule = \OpenEMR\Services\LBF\Controller\GenerateController::categoryRule($layoutSpec);
            $layoutAllowed = is_array($layoutRule)
                && AclMain::aclCheckCore($layoutRule['section'], $layoutRule['value']);
        }
    }
    if ($groupOwned) {
        // Group-encounter LBF forms have no patient owner. Authorize them from the
        // active group encounter, groups|glog, and that encounter's sensitivity and category.
        $sessionGroup = \OpenEMR\Services\LBF\Values::asInt($session->get('therapy_group'));
        $sessionEncounter = \OpenEMR\Services\LBF\Values::asInt($session->get('encounter'));
        $groupRow = QueryUtils::querySingleRow(
            "SELECT sensitivity, pc_catid FROM form_groups_encounter WHERE group_id = ? AND encounter = ?",
            [$ownerGroup, $ownerEncounter]
        );
        $sensitivity = is_array($groupRow) && is_string($groupRow['sensitivity'] ?? null) ? $groupRow['sensitivity'] : '';
        $sensitivityAllowed = $sensitivity === '' || AclMain::aclCheckCore('sensitivities', $sensitivity);
        $categoryAllowed = true;
        $pcCatId = is_array($groupRow) ? \OpenEMR\Services\LBF\Values::asInt($groupRow['pc_catid'] ?? 0) : 0;
        if ($pcCatId > 0) {
            $spec = AclMain::fetchPostCalendarCategoryACO($pcCatId);
            if (is_string($spec) && $spec !== '') {
                $rule = \OpenEMR\Services\LBF\Controller\GenerateController::categoryRule($spec);
                $categoryAllowed = is_array($rule) && AclMain::aclCheckCore($rule['section'], $rule['value']);
            }
        }
        $encounterAllowed = is_array($groupRow)
            && $sessionGroup === $ownerGroup
            && $sessionEncounter === $ownerEncounter
            && (
                AclMain::aclCheckCore('admin', 'super')
                || AclMain::aclCheckCore('groups', 'glog', '', ['view', 'write'])
            )
            && $sensitivityAllowed
            && $categoryAllowed;
    } elseif ($ownerEncounter > 0) {
        $policy = $ownerPid > 0 ? $reader->encounterPolicy($ownerPid, $ownerEncounter) : null;
        $encounterAllowed = $reader->encounterOwnedBy($ownerPid, $ownerEncounter)
            && is_array($policy)
            && \OpenEMR\Services\LBF\OpenForm::mayOpenEncounter($policy);
    } else {
        // Saved portal LBF/HIS forms have encounter 0. Portal Dashboard staff may chart/download
        // them without opening the patient's chart in the core session, so authorize via portal/docs
        // or session-scoped encounter notes ACL.
        $encounterAllowed = $visitid === 0
            && (
                AclMain::aclCheckCore('admin', 'super')
                || AclMain::aclCheckCore('patientportal', 'portal')
                || (
                    $ownerPid === (int) $pid
                    && (
                        AclMain::aclCheckCore('encounters', 'notes')
                        || AclMain::aclCheckCore('encounters', 'notes_a')
                    )
                )
            );
    }
    $demographicsAllowed = $groupOwned
        || $ownerPid === \OpenEMR\Common\Session\PatientSessionUtil::getPid()
        || AclMain::aclCheckCore('admin', 'super')
        || AclMain::aclCheckCore('patients', 'demo');
    $mayPrint = is_array($formOwner)
        && ($ownerPid > 0 || $groupOwned)
        && $encounterAllowed
        && $layoutAllowed
        && $demographicsAllowed;
    $denied = $mayPrint ? '' : "Unauthorized attempt to view LBF form " . $formid;
} else {
    $patientid = is_scalar($pid) ? intval($pid) : 0;
    $denied = '';
    $requestedFormName = $formname;
    if ($requestedFormName !== '' && !AclMain::aclCheckCore('admin', 'super')) {
        $layoutSpec = (new \OpenEMR\Services\LBF\LayoutCatalog())->acoSpec($requestedFormName);
        if ($layoutSpec !== '') {
            $layoutRule = \OpenEMR\Services\LBF\Controller\GenerateController::categoryRule($layoutSpec);
            if (!is_array($layoutRule) || !AclMain::aclCheckCore($layoutRule['section'], $layoutRule['value'])) {
                $denied = "Unauthorized attempt to print LBF layout " . $requestedFormName;
            }
        }
    }
    // Resolve the effective visit (explicit visitid or session encounter) before checking access.
    $effectiveVisit = $visitid > 0 ? $visitid : (is_scalar($encounter ?? 0) ? intval($encounter ?? 0) : 0);
    if ($denied === '' && $effectiveVisit > 0) {
        $reader = new \OpenEMR\Services\LBF\LbfReader();
        $policy = $patientid > 0 ? $reader->encounterPolicy($patientid, $effectiveVisit) : null;
        if (
            !$reader->encounterOwnedBy($patientid, $effectiveVisit)
            || !is_array($policy)
            || !\OpenEMR\Services\LBF\OpenForm::mayOpenEncounter($policy)
        ) {
            $denied = "Unauthorized attempt to print an LBF form for visit " . $effectiveVisit;
        }
    }
}
if ($denied !== '') {
    ServiceContainer::getLogger()->warning(
        "An attempt was made to view an LBF form the user may not open",
        ['user-id' => $session->get('authUserID') ?? '', 'requested-formid' => $formid, 'requested-visitid' => $visitid]
    );
    EventAuditLogger::getInstance()->newEvent(
        "security-access",
        $session->get('authUser') ?? '',
        $session->get('authProvider') ?? '',
        0,
        $denied
    );
    http_response_code(404);
    die(xlt('Form not found'));
}
if ($formid > 0) {
    $patientid = $ownerPid;
    $visitid = $ownerEncounter;
    // Request-local globals drive lbf_current_value() without mutating the session chart.
    $pid = $ownerPid;
    $encounter = $ownerEncounter;
    $formname = is_array($formOwner) ? (string) $formOwner['formdir'] : '';
    $dateofservice = $visitid > 0 ? fetchDateService($visitid) : '';
} else {
    if ($visitid <= 0) {
        $visitid = (int) $encounter;
    }
    $dateofservice = fetchDateService($visitid);
}

$patientname = getPatientName($patientid);
$patientdob = getPatientData($patientid, "DOB");

// True if to display as a form to complete, false to display as information.
$isblankform = empty($_REQUEST['isform']) ? 0 : 1;

$CPR = 4; // cells per row

$grparr = [];
getLayoutProperties($formname, $grparr, '*');
$lobj = $grparr[''];
$formtitle = $lobj['grp_title'];
$grp_last_update = $lobj['grp_last_update'];

if (!empty($lobj['grp_columns'])) {
    $CPR = intval($lobj['grp_columns']);
}
if (!empty($lobj['grp_size'   ])) {
    $FONTSIZE = intval($lobj['grp_size']);
}
if ($lobj['grp_services']) {
    $LBF_SERVICES_SECTION = $lobj['grp_services'] == '*' ? '' : $lobj['grp_services'];
}
if ($lobj['grp_products']) {
    $LBF_PRODUCTS_SECTION = $lobj['grp_products'] == '*' ? '' : $lobj['grp_products'];
}
if ($lobj['grp_diags'   ]) {
    $LBF_DIAGS_SECTION    = $lobj['grp_diags'   ] == '*' ? '' : $lobj['grp_diags'   ];
}

// Check access control.
if (!empty($lobj['aco_spec'])) {
    $LBF_ACO = explode('|', (string) $lobj['aco_spec']);
}
if (!AclMain::aclCheckCore('admin', 'super') && !empty($LBF_ACO)) {
    if (!AclMain::aclCheckCore($LBF_ACO[0], $LBF_ACO[1])) {
        AccessDeniedHelper::deny('Unauthorized access to LBF printable form');
    }
}

// Html2pdf fails to generate checked checkboxes properly, so write plain HTML
// if we are doing a visit-specific form to be completed.
// TODO - now use mPDF, so should test if still need this fix
$PDF_OUTPUT = !$formid || !$isblankform;

if ($PDF_OUTPUT) {
    $config_mpdf = ConfigMpdf::getConfigMpdf();
    $config_mpdf['margin_top'] *= 1.5;
    $config_mpdf['margin_bottom'] *= 1.5;
    $config_mpdf['margin_header'] = OEGlobalsBag::getInstance()->getInt('pdf_top_margin');
    $config_mpdf['margin_footer'] =  OEGlobalsBag::getInstance()->getInt('pdf_bottom_margin');
    $pdf = new mPDF($config_mpdf);
    $pdf->SetDisplayMode('real');
    if ($session->get('language_direction') === 'rtl') {
        $pdf->SetDirectionality('rtl');
    }
    ob_start();
}

if ($visitid && (isset($LBF_SERVICES_SECTION) || isset($LBF_DIAGS_SECTION) || isset($LBF_PRODUCTS_SECTION))) {
    require_once("$srcdir/FeeSheetHtml.class.php");
    $fs = new FeeSheetHtml($patientid, $visitid);
}

$fres = sqlStatement("SELECT * FROM layout_options " .
  "WHERE form_id = ? AND uor > 0 " .
  "ORDER BY group_id, seq", [$formname]);
?>
<?php if (!$PDF_OUTPUT) { ?>
<html>
<head>
<?php } ?>

<style>

<?php if ($PDF_OUTPUT) { ?>
td {
 font-family: Arial;
 font-weight: normal;
 font-size: <?php echo text($FONTSIZE); ?>pt;
}
<?php } else { ?>
body, td {
 font-family: Arial, Helvetica, sans-serif;
 font-weight: normal;
 font-size: <?php echo text($FONTSIZE); ?>pt;
}
body {
 padding: 5pt 5pt 5pt 5pt;
}
<?php } ?>

p.grpheader {
 font-family: Arial;
 font-weight: bold;
 font-size: <?php echo round($FONTSIZE * 1.00); ?>pt;
 margin-bottom: <?php echo round($FONTSIZE * 0.00); ?>pt;
 margin-top: <?php echo round($FONTSIZE * 0.44); ?>pt;
}

div.grpheader {
 font-family: Arial;
 font-weight: bold;
 font-size: <?php echo round($FONTSIZE * 1.00); ?>pt;
 color: #000000;
 background-color: #cccccc;
 padding: 2pt;
 margin-bottom: <?php echo round($FONTSIZE * 0.22); ?>pt;
 margin-top: <?php echo round($FONTSIZE * 0.22); ?>pt;
}

div.section {
 width: 98%;
<?php
  // html2pdf screws up the div borders when a div overflows to a second page.
  // Our temporary solution is to turn off the borders in the case where this
  // is likely to happen (i.e. where all form options are listed).
  // TODO - now use mPDF, so should test if still need this fix
if (!$isblankform) {
    ?>
border-style: solid;
border-width: 1px;
border-color: #ffffff #ffffff #ffffff #ffffff;
<?php } // below was 2 5 5 5 ?>
 padding: 0pt 5pt 0pt 5pt;
}
div.section table {
 border-collapse: collapse;
 width: 100%;
}
div.section td.stuff {
 vertical-align: top;
<?php if ($isblankform) { ?>
 height: 16pt;
<?php } ?>
}

<?php
// Generate widths for the various numbers of label columns and data columns.
for ($lcols = 1; $lcols < $CPR; ++$lcols) {
    $dcols = $CPR - $lcols;
    $lpct = intval(100 * $lcols / $CPR);
    $dpct = 100 - $lpct;
    echo "td.lcols$lcols { width: $lpct%; text-align: right; }\n";
    echo "td.dcols$dcols { width: $dpct%; }\n";
}
?>

.mainhead {
 font-weight: bold;
 font-size: <?php echo round($FONTSIZE * 1.56); ?>pt;
 text-align: center;
}

.subhead {
 font-weight: bold;
 font-size: <?php echo round($FONTSIZE * 0.89); ?>pt;
}

.under {
 border-style: solid;
 border-width: 0 0 0px 0;
 border-color: #999999;
}

.RS {
 border-style: solid;
 border-width: 0 0 1px 0;
 border-color: #999999;
}

.RO {
 border-style: solid;
 border-width: 1px 1px 1px 1px !important;
 border-color: #999999;
}

.ftitletable {
 width: 100%;
 margin: 0 0 8pt 0;
}
.ftitlecell1 {
 width: 33%;
 vertical-align: top;
 text-align: left;
 font-size: <?php echo round($FONTSIZE * 1.56); ?>pt;
 font-weight: bold;
}
.ftitlecell2 {
 width: 33%;
 vertical-align: top;
 text-align: right;
 font-size: <?php echo text($FONTSIZE); ?>pt;
}
.ftitlecellm {
 width: 34%;
 vertical-align: top;
 text-align: center;
 font-size: <?php echo round($FONTSIZE * 1.56); ?>pt;
 font-weight: bold;
}
</style>

<?php if (!$PDF_OUTPUT) { ?>
</head>
<body bgcolor='#ffffff'>
<?php } ?>

<form>

<?php
// Generate header with optional logo.
$logo = '';
$ma_logo_path = "sites/" . $session->get('site_id') . "/images/ma_logo.png";
if (is_file("$webserver_root/$ma_logo_path")) {
    $logo = "$web_root/$ma_logo_path";
}

echo genFacilityTitle($formtitle, -1, $logo);

if ($PDF_OUTPUT) {
    echo genPatientHeaderFooter(intval($patientid), $DOS = $dateofservice);
}
?>

<?php if ($isblankform) { ?>
<span class='subhead'>
    <?php echo xlt('Patient') ?>: ________________________________________ &nbsp;
    <?php echo xlt('Clinic') ?>: ____________________ &nbsp;
    <?php echo xlt('Date') ?>: ____________________<br />&nbsp;<br />
</span>
<?php } ?>

<?php

function lbf_printable_end_cell(): void
{
    global $item_count, $cell_count;
    if ($item_count > 0) {
        echo "</td>";
        $item_count = 0;
    }
}

function lbf_printable_end_row(): void
{
    global $cell_count, $CPR;
    lbf_printable_end_cell();
    if ($cell_count > 0) {
        for (; $cell_count < $CPR; ++$cell_count) {
            echo "<td></td>";
        }

        echo "</tr>\n";
        $cell_count = 0;
    }
}

$cell_count = 0;
$item_count = 0;

// This string is the active group levels. Each leading substring represents an instance of nesting.
$group_levels = '';

// This indicates if </table> will need to be written to end the fields in a group.
$group_table_active = false;

while ($frow = sqlFetchArray($fres)) {
    $this_group   = $frow['group_id'];
    $titlecols    = $frow['titlecols'];
    $datacols     = $frow['datacols'];
    $data_type    = $frow['data_type'];
    $field_id     = $frow['field_id'];
    $list_id      = $frow['list_id'];
    $edit_options = is_string($frow['edit_options']) ? $frow['edit_options'] : null;
    $jump_new_row      = LayoutsUtils::isOption($edit_options, 'J');
    $prepend_blank_row = LayoutsUtils::isOption($edit_options, 'K');

    $currvalue = '';
    if ($formid || $visitid) {
        $currvalue = lbf_current_value($frow, $formid, $visitid);
    }

    // Skip this field if it's a form with data and skip conditions call for that.
    // Note this also accumulates info for subsequent skip tests.
    if (!$isblankform && isSkipped($frow, $currvalue) == 'skip') {
        continue;
    }

    if ($currvalue === false) {
        // Should not happen.
        error_log("Function lbf_current_value() failed for field '" . errorLogEscape($field_id) . "'.");
        continue;
    }

    // Skip this field if its do-not-print option is set.
    if (LayoutsUtils::isOption($edit_options, 'X')) {
        continue;
    }

    $this_levels = $this_group;
    $i = 0;
    $mincount = min(strlen((string) $this_levels), strlen($group_levels));
    while ($i < $mincount && $this_levels[$i] == $group_levels[$i]) {
        ++$i;
    }
    // $i is now the number of initial matching levels.

    // If ending a group or starting a subgroup, terminate the current row and its table.
    if ($group_table_active && ($i != strlen($group_levels) || $i != strlen((string) $this_levels))) {
        lbf_printable_end_row();
        echo " </table>\n";
        $group_table_active = false;
    }

    // Close any groups that we are done with.
    while (strlen($group_levels) > $i) {
        $gname = $grparr[$group_levels]['grp_title'];
        $group_levels = substr($group_levels, 0, -1); // remove last character
        echo "</div>\n";
        echo "</nobreak>\n";
    }

    // If there are any new groups, open them.
    while ($i < strlen((string) $this_levels)) {
        lbf_printable_end_row();
        if ($group_table_active) {
            echo " </table>\n";
            $group_table_active = false;
        }

        $group_levels .= $this_levels[$i++];
        $gname = $grparr[substr($group_levels, 0, $i)]['grp_title'];
        $subtitle = xl_layout_label($grparr[substr($group_levels, 0, $i)]['grp_subtitle']);

        // This is also for mPDF. Telling it that the following stuff should
        // start on a new page if there is not otherwise room for it on this page.
        echo "<nobreak>\n";
        echo "<div class='grpheader'>" . text(xl_layout_label($gname)) . "</div>\n";
        echo "<div class='section'>\n";
        echo " <table border='0' cellpadding='0'>\n";
        echo "  <tr>";
        for ($i = 1; $i <= $CPR; ++$i) {
            $tmp = $i % 2 ? 'lcols1' : 'dcols1';
            echo "<td class='" . attr($tmp) . "'></td>";
        }
        echo "</tr>\n";
        if ($subtitle) {
            // There is a group subtitle so show it.
            echo "<tr><td class='bold' style='color:#0000ff' colspan='" . attr($CPR) . "'>" . text($subtitle) . "</td></tr>\n";
            echo "<tr><td class='bold' style='height:4pt' colspan='" . attr($CPR) . "'></td></tr>\n";
        }
        $group_table_active = true;
    }

    // Handle starting of a new row.
    if (($cell_count + $titlecols + $datacols) > $CPR || $cell_count == 0 || $prepend_blank_row || $jump_new_row) {
        lbf_printable_end_row();
        if ($prepend_blank_row) {
            echo "  <tr><td class='text' style='font-size:25%' colspan='" . attr($CPR) . "'>&nbsp;</td></tr>\n";
        }
        if (LayoutsUtils::isOption($edit_options, 'RS')) {
            echo " <tr class='RS'>";
        } elseif (LayoutsUtils::isOption($edit_options, 'RO')) {
            echo " <tr class='RO'>";
        } else {
            echo " <tr>";
        }
    }

    if ($item_count == 0 && $titlecols == 0) {
        $titlecols = 1;
    }

    // Handle starting of a new label cell.
    if ($titlecols > 0) {
        lbf_printable_end_cell();
        if (LayoutsUtils::isOption($edit_options, 'SP')) {
            $datacols = 0;
            $titlecols = $CPR;
        }
        echo "<td colspan='" . attr($titlecols) . "' ";
        echo "class='lcols" . attr($titlecols) . " stuff " . (($frow['uor'] == 2) ? "required'" : "bold'");
        if ($cell_count == 2) {
            echo " style='padding-left:10pt'";
        }
        // echo " nowrap>"; // html2pdf misbehaves with this.
        // TODO - now use mPDF, so should test if still need this fix
        echo ">";
        $cell_count += $titlecols;
    }
    ++$item_count;

    echo "<b>";

    if ($frow['title']) {
        echo (text(xl_layout_label($frow['title'])));
    } else {
        echo "&nbsp;";
    }

    echo "</b>";

    // Handle starting of a new data cell.
    if ($datacols > 0) {
        lbf_printable_end_cell();
        if (LayoutsUtils::isOption($edit_options, 'DS')) {
            echo "<td colspan='" . attr($datacols) . "' class='dcols" . attr($datacols) . " stuff under RS' style='";
        } elseif (LayoutsUtils::isOption($edit_options, 'DO')) {
            echo "<td colspan='" . attr($datacols) . "' class='dcols" . attr($datacols) . " stuff under RO' style='";
        } else {
            echo "<td colspan='" . attr($datacols) . "' class='dcols" . attr($datacols) . " stuff under' style='";
        }

        if ($cell_count > 0) {
            echo "padding-left:5pt;";
        }
        if (in_array($data_type, [21,27,40])) {
            // Omit underscore for checkboxes, radio buttons and images.
            echo "border-width:0 0 0 0;";
        }
        echo "'>";
        $cell_count += $datacols;
    }

    ++$item_count;

    if ($isblankform) {
        generate_print_field($frow, $currvalue);
    } else {
        // Address, telecom, and related-person fields show this form's patient,
        // who need not be the chart open in the session.
        if (is_array($frow)) {
            $frow['display_pid'] = $patientid;
        }
        $s = generate_display_field($frow, $currvalue);
        if ($s === '') {
            $s = '&nbsp;';
        }
        echo $s;
    }
}

// Close all open groups.
if ($group_table_active) {
    lbf_printable_end_row();
    echo " </table>\n";
    $group_table_active = false;
}
while (strlen($group_levels)) {
    $gname = $grparr[$group_levels]['grp_title'];
    $group_levels = substr($group_levels, 0, -1); // remove last character
    echo "</div>\n";
    echo "</nobreak>\n";
}

$fs = false;
if ($fs && (isset($LBF_SERVICES_SECTION) || isset($LBF_DIAGS_SECTION))) {
    $fs->loadServiceItems();
}

if ($fs && isset($LBF_SERVICES_SECTION)) {
    $s = '';
    foreach ($fs->serviceitems as $li) {
        // Skip diagnoses; those would be in the Diagnoses section below.
        if ($code_types[$li['codetype']]['diag']) {
            continue;
        }
        $s .= "  <tr>\n";
        $s .= "   <td class='text'>" . text($li['code']) . "&nbsp;</td>\n";
        $s .= "   <td class='text'>" . text($li['code_text']) . "&nbsp;</td>\n";
        $s .= "  </tr>\n";
    }
    if ($s) {
        echo "<nobreak>\n";
        echo "<div class='grpheader'>" . xlt('Services') . "</div>\n";
        echo "<div class='section'>\n";
        echo " <table border='0' cellpadding='0' style='width:'>\n";
        echo $s;
        echo " </table>\n";
        echo "</div>\n";
        echo "</nobreak>\n";
    }
} // End Services Section

if ($fs && isset($LBF_PRODUCTS_SECTION)) {
    $s = '';
    $fs->loadProductItems();
    foreach ($fs->productitems as $li) {
        $s .= "  <tr>\n";
        $s .= "   <td class='text'>" . text($li['code_text']) . "&nbsp;</td>\n";
        $s .= "   <td class='text' align='right'>" . text($li['units']) . "&nbsp;</td>\n";
        $s .= "  </tr>\n";
    }
    if ($s) {
        echo "<nobreak>\n";
        echo "<div class='grpheader'>" . xlt('Products') . "</div>\n";
        echo "<div class='section'>\n";
        echo " <table border='0' cellpadding='0' style='width:'>\n";
        echo $s;
        echo " </table>\n";
        echo "</div>\n";
        echo "</nobreak>\n";
    }
} // End Products Section

if ($fs && isset($LBF_DIAGS_SECTION)) {
    $s = '';
    foreach ($fs->serviceitems as $li) {
        // Skip anything that is not a diagnosis; those are in the Services section above.
        if (!$code_types[$li['codetype']]['diag']) {
            continue;
        }
        $s .= "  <tr>\n";
        $s .= "   <td class='text'>" . text($li['code']) . "&nbsp;</td>\n";
        $s .= "   <td class='text'>" . text($li['code_text']) . "&nbsp;</td>\n";
        $s .= "  </tr>\n";
    }
    if ($s) {
        echo "<nobreak>\n";
        echo "<div class='grpheader'>" . xlt('Diagnoses') . "</div>\n";
        echo "<div class='section'>\n";
        echo " <table border='0' cellpadding='0' style='width:'>\n";
        echo $s;
        echo " </table>\n";
        echo "</div>\n";
        echo "</nobreak>\n";
    }
} // End Services Section

?>

<p style='text-align:center' class='small'>
  <?php echo text(xl('Rev.') . ' ' . substr(is_scalar($grp_last_update) ? (string) $grp_last_update : '', 0, 10)); ?>
</p>

</form>
<?php
if ($PDF_OUTPUT) {
    $content = ob_get_clean();
    if (CurrentRequest::get()->query->has('return_content')) {
        echo js_escape($content);
        exit();
    }
    $pdf->writeHTML($content);
    $pdf->Output('form.pdf', 'I'); // D = Download, I = Inline
} else {
    ?>
<script>
 var win = top.printLogPrint ? top : opener.top;
 win.printLogPrint(window);
</script>
</body>
</html>
<?php } ?>
