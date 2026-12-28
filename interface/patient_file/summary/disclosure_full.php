<?php

/**
 * Patient disclosures main screen.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Visolve <vicareplus_engg@visolve.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) Visolve <vicareplus_engg@visolve.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");
$session = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
$pid = $session->get('pid', 0);
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . "/options.inc.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputInt;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\PhiAccessDisclosureService;
use OpenEMR\Core\Header;
use Symfony\Component\HttpFoundation\RedirectResponse;


// Control access
if (!AclMain::aclCheckCore('patients', 'disclosure')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/disclosure: Disclosures", xl("Disclosures"));
}
$authWrite = AclMain::aclCheckCore('patients', 'disclosure', '', 'write');
$authAddonly = AclMain::aclCheckCore('patients', 'disclosure', '', 'addonly');
$disclosureNotice = '';

// retrieve the user name
$res = sqlQuery("select username from users where username=?", [$session->get("authUser")]);
$uname = $res["username"];
// if the mode variable is set to disclosure, retrieve the values from 'disclosure_form ' in record_disclosure.php to store it in database.
if (isset($_POST["mode"]) && $_POST["mode"] == "disclosure") {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

    $dates = trim((string) $_POST['dates']);
    $event = trim((string) $_POST['form_disclosure_type']);
    $recipient_name = trim((string) $_POST['recipient_name']);
    $disclosure_desc = trim((string) $_POST['desc_disc']);
    $disclosure_id = trim($_POST['disclosure_id'] ?? '');
    if (isset($_POST["updatemode"]) && $_POST["updatemode"] == "disclosure_update") {
        if (!$authWrite) {
            echo xlt('Not Authorized');
            exit;
        }
        if (mb_strlen($recipient_name, 'UTF-8') > PhiAccessDisclosureService::MAX_RECIPIENT_LENGTH) {
            $disclosureNotice = xl('Recipient name must be 255 characters or fewer.');
        } else {
            // update the recorded disclosure in the extended_log table.
            $updated = EventAuditLogger::getInstance()->updateRecordedDisclosure($dates, $event, $recipient_name, $disclosure_desc, $disclosure_id, $pid);
            if (!$updated) {
                $disclosureNotice = xl('That disclosure is not on the open chart.');
            }
        }
    } else {
        if (!$authWrite && !$authAddonly) {
            echo xlt('Not Authorized');
            exit;
        }
        $patientId = $pid;
        $openPatient = is_int($patientId)
            ? $patientId > 0
            : (is_string($patientId) && ctype_digit($patientId) && (int) $patientId > 0 && (string) (int) $patientId === ltrim($patientId, '0'));
        $postedChart = CurrentRequest::get()->request->all()['chart_pid'] ?? null;
        $chartBound = is_int($postedChart)
            ? $postedChart
            : (is_string($postedChart) && ctype_digit($postedChart) ? (int) $postedChart : 0);
        $sessionChart = is_int($patientId)
            ? $patientId
            : (is_string($patientId) && ctype_digit($patientId) ? (int) $patientId : 0);
        if (!$openPatient) {
            $disclosureNotice = xl('Open a patient chart before recording a disclosure.');
        } elseif ($chartBound < 1 || $chartBound !== $sessionChart) {
            $disclosureNotice = xl('This disclosure was opened on a different chart. Close it and record it again.');
        } elseif (mb_strlen($recipient_name, 'UTF-8') > PhiAccessDisclosureService::MAX_RECIPIENT_LENGTH) {
            $disclosureNotice = xl('Recipient name must be 255 characters or fewer.');
        } else {
            try {
                EventAuditLogger::getInstance()->recordDisclosure(
                    $dates,
                    $event,
                    $pid,
                    $recipient_name,
                    $disclosure_desc,
                    $uname
                );
            } catch (\InvalidArgumentException) {
                $disclosureNotice = xl(
                    'That chart is no longer open. Close this form and record the disclosure again.'
                );
            }
        }
    }
    // added ajax submit to record_disclosure thus an exit() 12/19/17
    exit($disclosureNotice);
}

if (isset($_GET['deletelid'])) {
    CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);

    if (!$authWrite) {
        echo xlt('Not Authorized');
        exit;
    }

    $deletelid = $_GET['deletelid'];
    // function to delete the recorded disclosures
    $deleted = EventAuditLogger::getInstance()->deleteDisclosure($deletelid, $pid);
    if ($deleted) {
        (new RedirectResponse("disclosure_full.php"))->send();
        exit;
    }
    $disclosureNotice = xl('That disclosure is not on the open chart.');
}

$active = $_GET['active'] ?? '';
?>
<html>
<head>

    <?php Header::setupHeader(['common']); ?>

</head>

<body>
<div class="container mt-3">
    <div class="row">
        <div class="col-12">
            <?php
            if ($disclosureNotice !== '') {
                ServiceContainer::getTwig()->display('patient/partials/disclosure_notice.html.twig', ['notice' => $disclosureNotice]);
            }
            ?>
            <h2 class="title">
                <?php echo xlt('Disclosures'); ?>
                <?php echo xlt('for'); ?>&nbsp;
                <a href="../summary/demographics.php" onclick="top.restoreSession()">
                    <?php $pname = getPatientName($pid);
                    echo text($pname); ?>
                </a>
            </h2>
        </div>
        <div class="col-12">
            <?php if ($authWrite || $authAddonly) { ?>
                <a href="record_disclosure.php" class="btn btn-primary iframe" onclick="top.restoreSession()"><?php echo xlt('Record'); ?></a>
            <?php } ?>
            <a href="demographics.php" class="btn btn-primary" onclick="top.restoreSession()"> <?php echo xlt('View Patient') ?></a>
        </div>
        <div class="col-12 jumbotron mt-3 p-4">
            <?php
            $N = 15;
            $offset = InputInt::of(CurrentRequest::get()->query, 'offset') ?? InputInt::of(CurrentRequest::get()->request, 'offset') ?? 0;
            if ($offset < 0) {
                $offset = 0;
            }

            $disclQry = " SELECT el.id, el.event, el.recipient, el.description, el.date, CONCAT(u.fname, ' ', u.lname) as user_fullname FROM extended_log el" .
            " LEFT JOIN users u ON u.username = el.user " .
            " WHERE el.patient_id = ? AND el.event IN (SELECT option_id FROM list_options WHERE list_id='disclosure_type' AND activity = 1)" .
            " ORDER BY el.date DESC ";
            $r2 = sqlStatement($disclQry, [$pid]);
            $totalRecords = sqlNumRows($r2);

            $disclInnerQry = " SELECT el.id, el.event, el.recipient, el.description, el.date, CONCAT(u.fname, ' ', u.lname) as user_fullname FROM extended_log el" .
            " LEFT JOIN users u ON u.username = el.user" .
            " WHERE patient_id = ? AND event IN (SELECT option_id FROM list_options WHERE list_id = 'disclosure_type' AND activity = 1)" .
            " ORDER BY date DESC LIMIT ? OFFSET ?";

            $result2 = QueryUtils::fetchRecords($disclInnerQry, [$pid, $N, $offset]);
            $n = count($result2);
            $noOfRecordsLeft = ($totalRecords - $offset);
            if ($n > 0) {?>
            <div class="table-responsive">
                <table class="table table-borderless">
                    <tr>
                        <td colspan='5'><a href="disclosure_full.php" id='Submit' onclick="top.restoreSession()"><span><?php echo xlt('Refresh'); ?></span></a></td>
                    </tr>
                </table>
                <div id='pnotes'>
                    <table class="table table-borderless">
                        <tr class="showborder_head">
                            <th style='width: 120px';>&nbsp;</th>
                            <th width="140px"><?php echo xlt('Recipient Name'); ?></th>
                            <th width="140px"><?php echo xlt('Disclosure Type'); ?></th>
                            <th><?php echo xlt('Description'); ?></th>
                            <th><?php echo xlt('Provider'); ?></th>
                        </tr>
                    <?php
                    foreach ($result2 as $iter) { ?>
                        <!-- List the recipient name, description, date and edit and delete options-->
                        <tr class="noterow" height='25'>
                            <!--buttons for edit and delete.-->
                            <td class="align-top text-nowrap">
                                <?php if ($authWrite) { ?>
                                    <a href='<?php echo attr('record_disclosure.php?' . QueryString::buildUntyped(['editlid' => $iter['id']])); ?>' class='btn btn-primary btn-sm btn-edit iframe' onclick='top.restoreSession()'><?php echo xlt('Edit');?></a>
                                    <a href='#' class='deletenote btn btn-danger btn-delete btn-sm' id='<?php echo attr($iter['id']); ?>' onclick='top.restoreSession()'><?php echo xlt('Delete');?></a>
                                <?php } ?>
                            </td>
                            <td class="align-top" valign='top'><?php echo text($iter['recipient']);?>&nbsp;</td>
                            <td class='align-top' valign='top'><?php echo text(getListItemTitle('disclosure_type', $iter['event'])); ?>&nbsp;</td>
                            <td><?php echo text($iter['date']) . " " . nl2br(text($iter['description']));?>&nbsp;</td>
                            <td><?php echo text($iter['user_fullname']);?></td>
                        </tr>
                        <?php
                    }
            } else {?>
                    <br />
                    <!-- Display None, if there is no disclosure -->
                    <span colspan='3'><?php echo xlt('None{{Disclosure}}');?></span>
                    <?php
            }
            ?>
                    </table>
                    <table class="table table-borderless">
                        <tr>
                            <td>
                            <?php
                            if ($offset > ($N - 1) && $n != 0) {
                                echo "   <a class='link' href='disclosure_full.php?" . QueryString::buildUntyped(['active' => $active, 'offset' => (string) ($offset - $N)]) . "' onclick='top.restoreSession()'>[" . xlt('Previous') . "]</a>\n";
                            }
                            ?>

                            <?php

                            if ($n >= $N && $noOfRecordsLeft != $N) {
                                echo "&nbsp;&nbsp;   <a class='link' href='disclosure_full.php?" . QueryString::buildUntyped(['active' => $active, 'offset' => (string) ($offset + $N), 'leftrecords' => (string) $noOfRecordsLeft]) . "' onclick='top.restoreSession()'>[" . xlt('Next') . "]</a>\n";
                            }
                            ?>
                            </td>
                        </tr>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
$(function () {
    // todo, move this to a common library
    //for row highlight.
    $(".noterow").mouseover(function () {
        $(this).toggleClass("highlight");
    });
    $(".noterow").mouseout(function () {
        $(this).toggleClass("highlight");
    });

    //for deleting the disclosures
    $(".deletenote").click(function () {
        DeleteNote(this);
    });

    var DeleteNote = function (logevent) {
        if (confirm(<?php echo xlj('Are you sure you want to delete this disclosure?'); ?> + "\n " + <?php echo xlj('This action CANNOT be undone.'); ?>)) {
            top.restoreSession();
            window.location.replace(<?php echo js_escape('disclosure_full.php?' . QueryString::build(['csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session)])); ?> + '&deletelid=' + encodeURIComponent(logevent.id));
        }
    }

    $(".iframe").on('click', function(e) {
        e.preventDefault();e.stopPropagation();
        dlgopen('', '', 500, 310, '', '', {
            allowResize: true,
            allowDrag: true,
            dialogId: '',
            type: 'iframe',
            url: $(this).attr('href')
        });
    });

});
// for record disclosure dlgclose callback
function refreshme() {
    top.restoreSession();
    document.location.reload();
}
</script>
</body>
</html>
