<?php

/**
 * Display, enter, modify and manage patient notes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018-2020 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once('../../globals.php');
$srcdir = \OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir();
require_once($srcdir . '/options.inc.php');

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\UserService;
use OpenEMR\Services\Utils\DateFormatterUtils;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$pid = PatientSessionUtil::getPid();
$userauthorized = OEGlobalsBag::getInstance()->get('userauthorized', 0);
$result_count = 0;
$result_sent_count = 0;
$notes_sent_count = 0;

// Switching to another patient needs a CSRF token in the link.
$request = CurrentRequest::get();
$setPid = $request->query->getInt('set_pid');
if ($setPid > 0) {
    PatientSessionUtil::requireCsrfForLinkSwitch($request, $setPid);
    setpid($setPid);
}

// form parameter docid can be passed to restrict the display to a document.
$docid = empty($_REQUEST['docid']) ? 0 : 0 + $_REQUEST['docid'];

// form parameter orderid can be passed to restrict the display to a procedure order.
$orderid = empty($_REQUEST['orderid']) ? 0 : intval($_REQUEST['orderid']);

$patient_id = $pid;

$userService = new UserService();

if ($docid) {
    $row = sqlQuery("SELECT foreign_id FROM documents WHERE id = ?", [$docid]);
    $patient_id = intval($row['foreign_id']);
} elseif ($orderid) {
    $row = sqlQuery("SELECT patient_id FROM procedure_order WHERE procedure_order_id = ?", [$orderid]);
    $patient_id = intval($row['patient_id']);
}

// Check authorization.
if (!AclMain::aclCheckCore('patients', 'notes', '', ['write','addonly'])) {
    AccessDeniedHelper::deny('Unauthorized access to patient notes');
}

// the number of records to display per screen
$N = 15;
$M = 15;

$mode   = $_REQUEST['mode'] ?? null;
$offset = $_REQUEST['offset'] ?? null;
$offset_sent = $_REQUEST['offset_sent'] ?? null;
$form_active = $_REQUEST['form_active'] ?? null;
$form_inactive = $_REQUEST['form_inactive'] ?? null;
$noteid = $_REQUEST['noteid'] ?? null;
$form_doc_only = isset($_POST['mode']) ? (empty($_POST['form_doc_only']) ? 0 : 1) : 1;
if (!empty($_REQUEST['s']) && ($_REQUEST['s'] == '1')) {
    $inbox = "";
    $outbox = "current";
    $inbox_style = "style='display:none;border:5px solid var(--white);'";
    $outbox_style = "style='border:5px solid var(--white);'";
} else {
    $inbox = "current";
    $outbox = "";
    $inbox_style = "style='border:5px solid var(--white);'";
    $outbox_style = "style='display:none;border:5px solid var(--white);'";
}

$offset ??= 0;

$offset_sent ??= 0;

// Collect active variable and applicable query parameters for links
if ($form_active) {
    $active = '1';
    $activityParams = ['form_active' => '1'];
} elseif ($form_inactive) {
    $active = '0';
    $activityParams = ['form_inactive' => '1'];
} else {
    $active = 'all';
    $activityParams = [];
    $form_active = '0';
    $form_inactive = '0';
}

// this code handles changing the state of activity tags when the user updates
// them through the interface
if (isset($mode)) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

    if ($mode == "update") {
        foreach ($_POST as $var => $val) {
            if (str_starts_with((string) $var, 'act')) {
                $id = str_replace("act", "", $var);
                if ($_POST["chk$id"]) {
                    reappearPnote($id, $patient_id);
                } else {
                    disappearPnote($id, $patient_id);
                }

                if ($docid) {
                    setGpRelation(1, $docid, 6, $id, !empty($_POST["lnk$id"]));
                }

                if ($orderid) {
                    setGpRelation(2, $orderid, 6, $id, !empty($_POST["lnk$id"]));
                }
            }
        }
    } elseif ($mode == "new") {
        $note = $_POST['note'];
        if ($noteid) {
            updatePnote($noteid, $note, $_POST['form_note_type'], $_POST['assigned_to'], '', !empty($_POST['form_datetime']) ? DateTimeToYYYYMMDDHHMMSS($_POST['form_datetime']) : '', $patient_id);
        } else {
            $noteid = addPnote(
                $patient_id,
                $note,
                $userauthorized,
                '1',
                $_POST['form_note_type'],
                $_POST['assigned_to'],
                !empty($_POST['form_datetime']) ? DateTimeToYYYYMMDDHHMMSS($_POST['form_datetime']) : ''
            );
        }

        if ($docid) {
            setGpRelation(1, $docid, 6, $noteid);
        }

        if ($orderid) {
            setGpRelation(2, $orderid, 6, $noteid);
        }

        $noteid = '';
    } elseif ($mode == "delete") {
        if ($noteid) {
            deletePnote($noteid, $patient_id);
            EventAuditLogger::getInstance()->newEvent("delete", $session->get('authUser'), $session->get('authProvider'), 1, "pnotes: id " . $noteid);
        }

        $noteid = '';
    }
    if ($mode != "delete" && $mode != "update") {
        exit(); // add exit for ajax save from pnotes_full_add.php sjp 12/20/2017
    }
}

$title = '';
$assigned_to = $session->get('authUser');
if ($noteid) {
    $prow = getPnoteById($noteid, 'title,assigned_to,body');
    $title = $prow['title'];
    $assigned_to = $prow['assigned_to'];
}

// Get the users list.  The "Inactive" test is a kludge, we should create
// a separate column for this.
$ures = sqlStatement("SELECT username, fname, lname FROM users " .
 "WHERE username != '' AND active = 1 AND " .
 "( info IS NULL OR info NOT LIKE '%Inactive%' ) " .
 "ORDER BY lname, fname");

$pres = getPatientData($patient_id, "lname, fname");
$patientname = $pres['lname'] . ", " . $pres['fname'];

// retrieve all notes
$result = getPnotesByDate(
    "",
    $active,
    'id,date,body,user,activity,title,assigned_to,message_status,update_date,update_by',
    $patient_id,
    $N,
    $offset,
    '',
    $docid,
    '',
    $orderid
);
$result_sent = getSentPnotesByDate(
    "",
    $active,
    'id,date,body,user,activity,title,assigned_to,message_status,update_date,update_by',
    $patient_id,
    $M,
    $offset_sent,
    '',
    $docid,
    '',
    $orderid
);
?>
<!DOCTYPE html>
<html>
<head>

    <?php Header::setupHeader(['common', 'opener']); ?>

<script>
/// todo, move this to a common library

$(function () {

    $("#dem_view").click( function() {
        toggle( $(this), "#DEM" );
    });

    // load divs

    // I can't find a reason to load this!
    /*$("#stats_div").load("stats.php",
        {
            csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
        }
    );*/

    $("#notes_div").load("pnotes_fragment.php",
        {
            csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
        }
    );

    tabbify();

    $(".note_modal").on('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        dlgopen('', '', 700, 400, '', '', {
            buttons: [
                {text: <?php echo xlj('Close'); ?>, close: true, style: 'default btn-sm'}
            ],
            allowResize: true,
            allowDrag: true,
            dialogId: '',
            type: 'iframe',
            url: $(this).attr('href')
        });
    });

});

function show_div(name){
  if(name == 'inbox'){
    document.getElementById('inbox_div').style.display = '';
    document.getElementById('outbox_div').style.display = 'none';
  }else{
    document.getElementById('inbox_div').style.display = 'none';
    document.getElementById('outbox_div').style.display = '';
  }
}

function refreshme() {
    top.restoreSession();
    document.location.reload();
}

function restoreSession() {
    return opener.top.restoreSession();
}
</script>
</head>
<body>

<div class="container mt-3" id="pnotes"> <!-- large outer DIV -->

    <form method='post' name='new_note' id="new_note" action='<?php echo attr('pnotes_full.php?' . QueryString::buildUntyped(['docid' => $docid, 'orderid' => $orderid, ...$activityParams])); ?>' onsubmit='return top.restoreSession()'>
        <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />

        <?php
        $title_docname = "";
        if ($docid) {
            $title_docname .= " " . xl("linked to document") . " ";
            $d = new Document($docid);
            $title_docname .= $d->get_url_file();
        }

        if ($orderid) {
            $title_docname .= " " . xl("linked to procedure order") . " $orderid";
        }

        $urlParams = ['docid' => $docid, 'orderid' => $orderid];
        $title = text(getPatientName($patient_id));
        ?>
    <title><?php echo $title; ?></title>
    <div class="row">
        <div class="col-12">
            <h3><?php echo xlt('Patient Messages') . text($title_docname) . " " . xlt('for');
            if (!$orderid) {
                ?><span>
                    <a href="../summary/demographics.php" onclick="return top.restoreSession()"><?php echo $title; ?></a>
                </span>
            <?php } else { ?>
                    <span><?php echo $title; ?></span><?php
            } ?>
            </h3>
        </div>
        <div class="row oe-margin-b-10">
            <div class="col-12">
            <div class="btn-group">
                    <a href="<?php echo attr('pnotes_full_add.php?' . QueryString::buildUntyped($urlParams)); ?>" class="btn btn-primary btn-add note_modal" onclick='return top.restoreSession()'><?php echo xlt('Add'); ?></a>
                    <?php if (!$orderid) { ?>
                        <a href="demographics.php" class="btn btn-secondary btn-back" onclick="top.restoreSession()"><?php echo xlt('Back to Patient'); ?></a>
                    <?php } ?>
                    <a href="<?php echo attr('pnotes_full.php?' . QueryString::buildUntyped([...$urlParams, ...$activityParams])); ?>" class="btn btn-secondary btn-update" id='Submit' onclick='return top.restoreSession()'><?php echo xlt('Refresh'); ?></a>
                    <a href="#" class="change_activity btn btn-secondary btn"><?php echo xlt('Update Active'); ?></a>
            </div>
            </div>

        </div>
        <div class="row oe-margin-b-10">
            <div class="col-12">
                <?php
                // Get the billing note if there is one.
                $billing_note = "";
                $colorbeg = "";
                $colorend = "";
                $resnote = getPatientData($patient_id, "billing_note");
                if (!empty($resnote['billing_note'])) {
                    $billing_note = $resnote['billing_note'];
                    $colorbeg = "<span class='text-danger'>";
                    $colorend = "</span>";
                }

                // Display what the patient owes
                $balance = get_patient_balance($patient_id);
                ?>

                <?php if ($billing_note || $balance) { ?>
                    <div class="table-responsive mt-1">
                        <table class="table">
                            <?php
                            if ($balance != "0") {
                                $formatted = oeFormatMoney($balance);
                                echo " <tr class='text billing'>\n";
                                echo "  <td>" . $colorbeg . xlt('Balance Due') .
                                    $colorend . "&nbsp;" . $colorbeg . text($formatted) .
                                    $colorend . "</td>\n";
                                echo " </tr>\n";
                            }

                            if ($billing_note) {
                                echo " <tr class='text billing'>\n";
                                echo "  <td>" . $colorbeg . xlt('Billing Note') .
                                    $colorend . "&nbsp;" . $colorbeg . text($billing_note) .
                                    $colorend . "</td>\n";
                                echo " </tr>\n";
                            }
                            ?>
                        </table>
                    </div>
                <?php } ?>
            </div>
        </div>

        <input type='hidden' name='mode' id="mode" value="new" />
        <input type='hidden' name='offset' id="offset" value="<?php echo attr($offset); ?>" />
        <input type='hidden' name='offset_sent' id="offset_sent" value="<?php echo attr($offset_sent); ?>" />
        <input type='hidden' name='form_active' id="form_active" value="<?php echo attr($form_active); ?>" />
        <input type='hidden' name='form_inactive' id="form_inactive" value="<?php echo attr($form_inactive); ?>" />
        <input type='hidden' name='noteid' id="noteid" value="<?php echo attr($noteid); ?>" />
        <input type='hidden' name='form_doc_only' id="form_doc_only" value="<?php echo attr($form_doc_only); ?>" />
    </form>

    <div class='tabContainer jumbotron p-4'>
        <?php if ($active === "all") { ?>
            <span><?php echo xlt('Show All'); ?></span>
        <?php } else { ?>
            <a href="<?php echo attr('pnotes_full.php?' . QueryString::buildUntyped($urlParams)); ?>" class="link btn btn-secondary" onclick="return top.restoreSession()"><span><?php echo xlt('Show All'); ?></span></a>
        <?php } ?>
        |
        <?php if ($active == '1') { ?>
            <span><?php echo xlt('Show Active'); ?></span>
        <?php } else { ?>
            <a href="<?php echo attr('pnotes_full.php?' . QueryString::buildUntyped(['form_active' => '1', ...$urlParams])); ?>" class="link btn btn-secondary" onclick="return top.restoreSession()"><span><?php echo xlt('Show Active'); ?></span></a>
        <?php } ?>
        |
        <?php if ($active == '0') { ?>
            <span><?php echo xlt('Show Inactive'); ?></span>
        <?php } else { ?>
            <a href="<?php echo attr('pnotes_full.php?' . QueryString::buildUntyped(['form_inactive' => '1', ...$urlParams])); ?>" class="link btn btn-secondary" onclick="return top.restoreSession()"><span><?php echo xlt('Show Inactive'); ?></span></a>
        <?php } ?>
        <div id='inbox_div' class="table-responsive">
            <form method='post' name='update_activity' id='update_activity'
                action="<?php echo attr('pnotes_full.php?' . QueryString::buildUntyped([...$urlParams, ...$activityParams])); ?>" onsubmit='return top.restoreSession()'>
                <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />

                <!-- start of previous notes DIV -->
                <div class="pat_notes">
                    <input type='hidden' name='mode' value="update" />
                    <input type='hidden' name='offset' id='offset' value="<?php echo attr($offset); ?>" />
                    <input type='hidden' name='offset_sent' id='offset_sent' value="<?php echo attr($offset_sent); ?>" />
                    <input type='hidden' name='noteid' id='noteid' value="0" />

                    <table class="table table-borderless text">
                    <?php if ($result != "") : ?>
                    </table>
                    <?php endif; ?>

                    <table class="table table-borderless text">
                        <?php
                        // display all of the notes for the day, as well as others that are active
                        // from previous dates, up to a certain number, $N

                        if ($result != "") {
                            echo " <tr class='showborder_head'>\n";
                            echo "  <th>" . xlt('Actions') . "</th>\n";
                            echo "  <th>" . xlt('Active{{Note}}') . "&nbsp;</th>\n";
                            echo "  <th>" . (($docid || $orderid) ? xlt('Linked') : '') . "</th>\n";
                            echo "  <th>" . xlt('Type') . "</th>\n";
                            echo "  <th>" . xlt('Content') . "</th>\n";
                            echo "  <th>" . xlt('Status') . "</th>\n";
                            echo "  <th>" . xlt('Last update') . "</th>\n";
                            echo "  <th>" . xlt('Update by') . "</th>\n";
                            echo " </tr>\n";

                            $result_count = 0;
                            foreach ($result as $iter) {
                                $result_count++;
                                $row_note_id = $iter['id'];

                                $linked = "";
                                if ($docid) {
                                    if (isGpRelation(1, $docid, 6, $row_note_id)) {
                                        $linked = "checked";
                                    } else {
                                        // Skip unlinked notes if that is requested.
                                        if ($form_doc_only) {
                                            continue;
                                        }
                                    }
                                } elseif ($orderid) {
                                    if (isGpRelation(2, $orderid, 6, $row_note_id)) {
                                        $linked = "checked";
                                    } else {
                                        // Skip unlinked notes if that is requested.
                                        if ($form_doc_only) {
                                            continue;
                                        }
                                    }
                                }

                                $body = $iter['body'];
                                $body = preg_replace('/(\sto\s)-patient-(\))/', '${1}' . $patientname . '${2}', (string) $body);
                                $body = preg_replace('/(\d{4}-\d{2}-\d{2} \d{2}:\d{2}\s\([^)(]+\s)(to)(\s[^)(]+\))/', '${1}' . xl('to{{Destination}}') . '${3}', (string) $body);
                                if (preg_match('/^\d\d\d\d-\d\d-\d\d \d\d\:\d\d /', (string) $body)) {
                                    $body = pnoteConvertLinks(nl2br(text(oeFormatPatientNote($body))));
                                } else {
                                    $body = text(oeFormatSDFT(strtotime((string) $iter['date'])) . date(' H:i', strtotime((string) $iter['date']))) .
                                    ' (' . text($iter['user']) . ') ' . pnoteConvertLinks(nl2br(text(oeFormatPatientNote($body))));
                                }

                                $checked = $iter["activity"] && $iter['message_status'] != "Done" ? "checked" : "";

                                // highlight the row if it's been selected for updating
                                if (!empty($_REQUEST['noteid']) && ($_REQUEST['noteid'] == $row_note_id)) {
                                    echo " <tr class='noterow highlightcolor' id='" . attr($row_note_id) . "'>\n";
                                } else {
                                    echo " <tr class='noterow' id='" . attr($row_note_id) . "'>\n";
                                }


                                echo "  <td class='text-nowrap'><a href='" . attr('pnotes_full_add.php?' . QueryString::buildUntyped([...$urlParams, 'trigger' => 'edit', 'noteid' => $row_note_id])) .
                                "' class='btn btn-primary btn-sm btn-edit note_modal' onclick='return top.restoreSession()'>" . xlt('Edit') . "</a>\n";

                                // display, or not, a button to delete the note
                                // if the user is an admin or if they are the author of the note, they can delete it
                                if (($iter['user'] == $session->get('authUser')) || (AclMain::aclCheckCore('admin', 'super', '', 'write'))) {
                                    echo " <a href='#' class='deletenote btn btn-danger btn-sm btn-delete' id='del" . attr($row_note_id) .
                                    "' title='" . xla('Delete this note') . "' onclick='return top.restoreSession()'>" .
                                    xlt('Delete') . "</a>\n";
                                }

                                echo "  </td>\n";


                                echo "  <td class='text font-weight-bold'>\n";
                                echo "   <input type='hidden' name='act" . attr($row_note_id) . "' value='1' />\n";
                                echo "   <input type='checkbox' name='chk" . attr($row_note_id) . "' $checked />\n";
                                echo "  </td>\n";

                                echo "  <td class='text font-weight-bold'>\n";
                                if ($docid || $orderid) {
                                    echo "   <input type='checkbox' name='lnk" . attr($row_note_id) . "' $linked />\n";
                                }

                                echo "  </td>\n";

                                echo "  <td class='font-weight-bold notecell' id='" . attr($row_note_id) . "'>" .
                                "<a href='" . attr('pnotes_full_add.php?' . QueryString::buildUntyped([...$urlParams, 'trigger' => 'edit', 'noteid' => $row_note_id])) . "' class='note_modal' onclick='return top.restoreSession()'>\n";
                                // Modified 6/2009 by BM to incorporate the patient notes into the list_options listings
                                echo generate_display_field(['data_type' => '1','list_id' => 'note_type'], $iter['title']);
                                echo "  </a></td>\n";

                                echo "  <td class='notecell' id='" . attr($row_note_id) . "'>\n";
                                echo "   $body";
                                echo "  </td>\n";
                                echo "  <td class='notecell' id='" . attr($row_note_id) . "'>\n";
                                $statusTitle = getListItemTitle("message_status", $iter['message_status']);
                                echo is_string($statusTitle) ? text($statusTitle) : '';
                                echo "  </td>\n";
                                echo "  <td class='notecell'>";
                                echo text(DateFormatterUtils::oeFormatDateTime($iter['update_date']));
                                echo "  </td>\n";
                                echo "  <td class='notecell'>";
                                $updateBy = $userService->getUser($iter['update_by']);
                                echo !is_null($updateBy) ? text($updateBy['fname']) . ' ' . text($updateBy['lname']) : '';
                                echo "  </td>\n";
                                echo " </tr>\n";
                            }
                        } else {
                            // no results
                            print "<tr><td colspan='3' class='text'>" . xlt('None{{Note}}') . ".</td></tr>\n";
                        }
                        ?>
                    </table>
                </div>
            </form>

            <table class="table table-borderless">
                <tr>
                    <td>
                        <?php
                        if ($offset > ($N - 1)) {
                            $offsetN = $offset - $N;
                            echo "   <a class='link' href='" . attr('pnotes_full.php?' . QueryString::buildUntyped([
                                ...$urlParams,
                                'form_active' => $form_active,
                                'form_inactive' => $form_inactive,
                                'form_doc_only' => $form_doc_only,
                                'offset' => $offsetN,
                                ...$activityParams,
                            ])) . "' onclick='return top.restoreSession()'>[" .
                                xlt('Previous') . "]</a>\n";
                        }
                        ?>
                    </td>
                    <td class="text-right">
                        <?php
                        if ($result_count == $N) {
                            $offsetN = $offset + $N;
                            echo "   <a class='link' href='" . attr('pnotes_full.php?' . QueryString::buildUntyped([
                                ...$urlParams,
                                'form_active' => $form_active,
                                'form_inactive' => $form_inactive,
                                'form_doc_only' => $form_doc_only,
                                'offset' => $offsetN,
                                ...$activityParams,
                            ])) . "' onclick='return top.restoreSession()'>[" .
                                xlt('Next') . "]</a>\n";
                        }
                        ?>
                    </td>
                </tr>
            </table>
        </div>

        <div id='outbox_div table-resonsive' <?php echo $outbox_style; ?> >
            <table class="table table-borderless text">
                <?php if ($result_sent != "") : ?>
                    <tr>
                        <td colspan="5" class="p-1">
                            <a href="<?php echo attr('pnotes_full.php?' . QueryString::buildUntyped([...$urlParams, 's' => '1', ...$activityParams])); ?>"
                                id='Submit' onclick='return top.restoreSession()'><?php echo xlt('Refresh'); ?></a>
                        </td>
                    </tr>
                </table>
                <?php endif; ?>

            <table class="table table-borderless text w-75">
                <?php
                // display all of the notes for the day, as well as others that are active
                // from previous dates, up to a certain number, $N

                if ($result_sent != "") {
                    echo " <tr class='showborder_head'>\n";
                    echo "  <th>&nbsp;</th>\n";
                    echo "  <th>" . xlt('Active{{Note}}') . "&nbsp;</th>\n";
                    echo "  <th>" . (($docid || $orderid) ? xlt('Linked') : '') . "</th>\n";
                    echo "  <th>" . xlt('Type') . "</th>\n";
                    echo "  <th>" . xlt('Content') . "</th>\n";
                    echo " </tr>\n";

                    $result_sent_count = 0;
                    foreach ($result_sent as $iter) {
                        $result_sent_count++;
                        $row_note_id = $iter['id'];

                        $linked = "";
                        if ($docid) {
                            if (isGpRelation(1, $docid, 6, $row_note_id)) {
                                $linked = "checked";
                            } else {
                                // Skip unlinked notes if that is requested.
                                if ($form_doc_only) {
                                    continue;
                                }
                            }
                        } elseif ($orderid) {
                            if (isGpRelation(2, $orderid, 6, $row_note_id)) {
                                $linked = "checked";
                            } else {
                                // Skip unlinked notes if that is requested.
                                if ($form_doc_only) {
                                    continue;
                                }
                            }
                        }

                        $body = $iter['body'];
                        if (preg_match('/^\d\d\d\d-\d\d-\d\d \d\d\:\d\d /', (string) $body)) {
                            $body = pnoteConvertLinks(nl2br(text(oeFormatPatientNote($body))));
                        } else {
                            $body = text(oeFormatSDFT(strtotime((string) $iter['date'])) . date(' H:i', strtotime((string) $iter['date']))) .
                            ' (' . text($iter['user']) . ') ' . pnoteConvertLinks(nl2br(text(oeFormatPatientNote($body))));
                        }

                        $body = preg_replace('/(:\d{2}\s\()' . $patient_id . '(\sto\s)/', '${1}' . $patientname . '${2}', (string) $body);
                        $checked = $iter["activity"] && $iter['message_status'] != "Done" ? "checked" : "";

                        // highlight the row if it's been selected for updating
                        if ($_REQUEST['noteid'] == $row_note_id) {
                            echo " <tr class='noterow highlightcolor' id='" . attr($row_note_id) . "'>\n";
                        } else {
                            echo " <tr class='noterow' id='" . attr($row_note_id) . "'>\n";
                        }

                        echo "  <td><a href='" . attr('pnotes_full_add.php?' . QueryString::buildUntyped([...$urlParams, 'trigger' => 'edit', 'noteid' => $row_note_id])) .
                        "' class='btn btn-primary btn-sm btn-edit note_modal' onclick='return top.restoreSession()'>" . xlt('Edit') . "</a>\n";

                        // display, or not, a button to delete the note
                        // if the user is an admin or if they are the author of the note, they can delete it
                        if (($iter['user'] == $session->get('authUser')) || (AclMain::aclCheckCore('admin', 'super', '', 'write'))) {
                            echo " <a href='#' class='deletenote btn btn-danger btn-sm btn-delete' id='del" . attr($row_note_id) .
                            "' title='" . xla('Delete this note') . "' onclick='return restoreSession()'><span>" .
                            xlt('Delete') . "</span>\n";
                        }

                        echo "  </td>\n";


                        echo "  <td class='text font-weight-bold'>\n";
                        echo "   <input type='hidden' name='act" . attr($row_note_id) . "' value='1' />\n";
                        echo "   <input type='checkbox' name='chk" . attr($row_note_id) . "' $checked />\n";
                        echo "  </td>\n";

                        echo "  <td class='text font-weight-bold'>\n";
                        if ($docid || $orderid) {
                            echo "   <input type='checkbox' name='lnk" . attr($row_note_id) . "' $linked />\n";
                        }

                        echo "  </td>\n";

                        echo "  <td class='font-weight-bold notecell' id='" . attr($row_note_id) . "'>" .
                        "<a href='" . attr('pnotes_full_add.php?' . QueryString::buildUntyped([...$urlParams, 'trigger' => 'edit', 'noteid' => $row_note_id])) . "' class='note_modal' onclick='return top.restoreSession()'>\n";
                        // Modified 6/2009 by BM to incorporate the patient notes into the list_options listings
                        echo generate_display_field(['data_type' => '1','list_id' => 'note_type'], $iter['title']);
                        echo "  </a></td>\n";

                        echo "  <td class='notecell' id='" . attr($row_note_id) . "'>\n";
                        echo "   $body";
                        echo "  </td>\n";
                        echo " </tr>\n";

                        $notes_sent_count++;
                    }
                } else {
                    // no results
                    print "<tr><td colspan='3' class='text'>" . xlt('None{{Result}}') . ".</td></tr>\n";
                }
                ?>
            </table>

            <table class="table table-borderless">
                <tr>
                    <td>
                        <?php
                        if ($offset_sent > ($M - 1)) {
                            $offsetSentM = $offset_sent - $M;
                            echo "   <a class='link' href='" . attr('pnotes_full.php?' . QueryString::buildUntyped([
                                ...$urlParams,
                                's' => '1',
                                'form_active' => $form_active,
                                'form_inactive' => $form_inactive,
                                'form_doc_only' => $form_doc_only,
                                'offset_sent' => $offsetSentM,
                                ...$activityParams,
                            ])) . "' onclick='return top.restoreSession()'>[" .
                            xlt('Previous') . "]</a>\n";
                        }
                        ?>
                    </td>
                    <td>
                        <?php
                        if ($result_sent_count == $M) {
                            $offsetSentM = $offset_sent + $M;
                            echo "   <a class='link' href='" . attr('pnotes_full.php?' . QueryString::buildUntyped([
                                ...$urlParams,
                                's' => '1',
                                'form_active' => $form_active,
                                'form_inactive' => $form_inactive,
                                'form_doc_only' => $form_doc_only,
                                'offset_sent' => $offsetSentM,
                                ...$activityParams,
                            ])) . "' onclick='return top.restoreSession()'>[" .
                            xlt('Next') . "]</a>\n";
                        }
                        ?>
                    </td>
                </tr>
            </table>
        </div>
    </div>
</div> <!-- end outer 'pnotes' -->
</body>
<script>
<?php
if ($setPid > 0) {
    $ndata = getPatientData($patient_id, "fname, lname, pubpid");
    ?>
 parent.left_nav.setPatient(<?php echo js_escape($ndata['fname'] . " " . $ndata['lname']) . "," .
     $patient_id . "," . js_escape($ndata['pubpid']) . ",window.name, null, " .
     ((new PatientService())->hasPictureForPid($patient_id) ? 'true' : 'false'); ?>);
    <?php
}

// If this note references a new patient document, pop up a display
// of that document.
//
if ($noteid) {
    $prow = getPnoteById($noteid, 'body');
    if (preg_match('/New scanned document (\d+): [^\n]+\/([^\n]+)/', (string) $prow['body'], $matches)) {
        $docid = $matches[1];
        ?>
     window.open(<?php echo js_escape('../../../controller.php?' . QueryString::buildUntyped(['controller' => 'document', 'action' => 'retrieve', 'patient_id' => $patient_id, 'document_id' => $docid, 'as_file' => 'false'])); ?>,
  '_blank', 'resizable=1,scrollbars=1,width=600,height=500');
        <?php
    }
}
?>
</script>

<script>
// jQuery stuff to make the page a little easier to use

$(function () {
    $("#appendnote").click(function() { AppendNote(); });
    $("#newnote").click(function() { NewNote(); });
    $("#printnote").click(function() { PrintNote(); });

    $(".change_activity").click(function() { top.restoreSession(); $("#update_activity").submit(); });

    $(".deletenote").click(function() { DeleteNote(this); });

    $(".noterow").mouseover(function() { $(this).toggleClass("highlight"); });
    $(".noterow").mouseout(function() { $(this).toggleClass("highlight"); });

    $("#note").focus();

    var NewNote = function () {
        top.restoreSession();
        $("#noteid").val('');
        $("#new_note").submit();
    }

    var AppendNote = function () {
        top.restoreSession();
        $("#new_note").submit();
    }

    var PrintNote = function () {
        top.restoreSession();
        window.open(<?php echo js_escape('pnotes_print.php?' . QueryString::buildUntyped(['noteid' => $noteid])); ?>, '_blank', 'resizable=1,scrollbars=1,width=600,height=500');
    }

    var DeleteNote = function(note) {
        if (confirm(<?php echo xlj('Are you sure you want to delete this note?'); ?> + '\n ' + <?php echo xlj('This action CANNOT be undone.'); ?>)) {
            top.restoreSession();
            // strip the 'del' part of the object's ID
            $("#noteid").val(note.id.replace(/del/, ""));
            $("#mode").val("delete");
            $("#new_note").submit();
        }
    }

});

</script>

</html>
