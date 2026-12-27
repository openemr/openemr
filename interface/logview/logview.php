<?php

/**
 * Log Viewer.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2017-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2024 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\KeyVersion;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Utils\DateFormatterUtils;

if (!AclMain::aclCheckCore('admin', 'users')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for admin/users: Logs Viewer", xl("Logs Viewer"));
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
if (!empty($_GET)) {
    CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);
}

?>
<html>
<head>
    <title><?php echo xlt('Logs Viewer'); ?></title>

    <?php Header::setupHeader(['datetime-picker']); ?>

    <style>
      .sortby {
        cursor: pointer;
      }
    </style>
    <script>
        //function to disable the event type field if the event name is disclosure
        function eventTypeChange(eventname) {
            if (eventname == "disclosure") {
                document.theform.type_event.disabled = true;
            } else {
                document.theform.type_event.disabled = false;
            }
        }

        // VicarePlus :: This invokes the find-patient popup.
        function sel_patient() {
            dlgopen('../main/calendar/find_patient_popup.php?pflag=0', '_blank', 500, 400);
        }

        // VicarePlus :: This is for callback by the find-patient popup.
        function setpatient(pid, lname, fname, dob) {
            var f = document.theform;
            f.form_patient.value = lname + ', ' + fname;
            f.form_pid.value = pid;
        }
    </script>
</head>
<body class="body_top">
    <div id="container_div" class="container-fluid">
        <div class="row">
            <div class="col-sm-12">
                <div class="clearfix">
                    <h2><?php echo xlt('Logs Viewer'); ?></h2>
                </div>
            </div>
        </div><!--end of header div-->
        <div class="container-fluid mb-3">
            <ul class="nav nav-pills">
                <li class="nav-item" id='li-main-log'>
                    <a href='#' class="active nav-link font-weight-bold" id='main-log-li'><?php echo xlt('Main Log'); ?></a>
                </li>
                <li class="nav-item" id='li-others-log'>
                    <a href='#' id='others-log-li' class="nav-link font-weight-bold"><?php echo xlt('Other Logs'); ?></a>
                </li>
            </ul>
        </div><!--end of nav-pills div-->
        <div class="row" id="main-log-div">
            <div class="col-sm-12">
                <div class="jumbotron jumbotron-fluid py-1">
                    <div class="col-sm-12 col-md-12 col-lg-12 p-0 m-0 px-1">
                        <?php
                        $err_message = 0;
                        $start_date = (!empty($_GET["start_date"])) ? DateTimeToYYYYMMDDHHMMSS($_GET["start_date"]) : date("Y-m-d") . " 00:00";
                        $end_date = (!empty($_GET["end_date"])) ? DateTimeToYYYYMMDDHHMMSS($_GET["end_date"]) : date("Y-m-d") . " 23:59";
                        /*
                        * Start date should not be greater than end date - Date Validation
                        */
                        if ($start_date > $end_date) {
                            echo "<table><tr class='alert'><td colspan='7'>";
                            echo xlt('Start Date should not be greater than End Date');
                            echo "</td></tr></table>";
                            $err_message = 1;
                        }

                        $form_patient = $_GET["form_patient"] ?? '';
                        $form_user = $_REQUEST['form_user'] ?? '';
                        $form_client_id = InputString::of(CurrentRequest::get()->query, 'form_client_id') ?? '';
                        $form_pid = $_REQUEST['form_pid'] ?? '';
                        if (empty($form_patient)) {
                            $form_pid = '';
                        }

                        $res = sqlStatement("select distinct LEFT(date,10) as date from log order by date desc limit 30");
                        for ($iter = 0; $row = sqlFetchArray($res); $iter++) {
                            $ret[$iter] = $row;
                        }

                        // Get the users list.
                        $sqlQuery = "SELECT username, fname, lname FROM users " .
                            "WHERE active = 1 AND ( info IS NULL OR info NOT LIKE '%Inactive%' ) ";

                        $ures = sqlStatement($sqlQuery);

                        $sortby = $_GET['sortby'] ?? '';
                        $direction = $_GET['direction'] ?? '';
                        ?>

                        <div class="jumbotron jumbotron-fluid bg-light p-1 m-0">
                            <h3 class="text-center"><?php echo xlt('Main Log'); ?></h3>
                            <form method="get" name="theform" id="theform">
                                <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
                                <input type="hidden" name="direction" id="direction" value="<?php echo !empty($direction) ? attr($direction) : 'asc'; ?>" />
                                <input type="hidden" name="sortby" id="sortby" value="<?php echo attr($sortby); ?>" />
                                <input type=hidden name="csum" value="" />
                                <input type=hidden name="show" value="show" />
                                <div class="form-row">
                                    <label class="col-sm-1 col-form-label" for="start_date"><?php echo xlt('Start Date'); ?>:</label>
                                    <div class="col-sm-3">
                                        <input class="datetimepicker form-control" type="text" size="18" name="start_date" id="start_date" value="<?php echo attr(DateFormatterUtils::oeFormatDateTime($start_date, 0)); ?>" title="<?php echo xla('Start Date'); ?>" />
                                    </div>
                                    <label class="col-sm-1 col-form-label" for="end_date"><?php echo xlt('End Date'); ?>:</label>
                                    <div class="col-sm-3">
                                        <input class="datetimepicker form-control" type="text" size="18" name="end_date" id="end_date" value="<?php echo attr(DateFormatterUtils::oeFormatDateTime($end_date, 0)); ?>" title="<?php echo xla('End Date'); ?>" />
                                    </div>
                                    <label class="col-sm-1 col-form-label" for="end_date"><?php echo xlt('Patient'); ?>:</label>
                                    <div class="col-sm-3">
                                        <input type='text' size='20' class='form-control' name='form_patient' id='form_patient' style='cursor:pointer;' value='<?php echo (!empty($form_patient)) ? attr($form_patient) : xla('Click To Select'); ?>' onclick='sel_patient()' title='<?php echo xla('Click to select patient'); ?>' />
                                        <input type='hidden' name='form_pid' value='<?php echo attr($form_pid); ?>' />
                                    </div>
                                </div>
                                <div class="form-row">
                                    <label class="col-sm-1 col-form-label" for="form_user"><?php echo xlt('User'); ?>:</label>
                                    <div class="col-sm-3">
                                        <select name='form_user' id='form_user' class='form-control'>
                                            <?php
                                            echo " <option value=''>" . xlt('All') . "</option>\n";
                                            while ($urow = sqlFetchArray($ures)) {
                                                if (empty(trim($urow['username'] ?? ''))) {
                                                    continue;
                                                }
                                                echo " <option value='" . attr($urow['username']) . "'";
                                                if ($urow['username'] == $form_user) {
                                                    echo " selected";
                                                }
                                                echo ">" . text($urow['lname']);
                                                if ($urow['fname']) {
                                                    echo ", " . text($urow['fname']);
                                                }
                                                echo "</option>\n";
                                            }
                                            ?>
                                        </select>
                                    </div>
                                    <label class="col-sm-1 col-form-label" for="form_client_id"><?php echo xlt('API Client'); ?>:</label>
                                    <div class="col-sm-3">
                                        <select name='form_client_id' id='form_client_id' class='form-control'>
                                            <?php
                                            echo " <option value=''>" . xlt('All') . "</option>\n";
                                            $clientRows = \OpenEMR\Common\Database\QueryUtils::fetchRecords("SELECT `client_id`, `client_name` FROM `oauth_clients` ORDER BY `client_name` ASC");
                                            $clientOptionFound = false;
                                            foreach ($clientRows as $clientRow) {
                                                $optionClientId = is_string($clientRow['client_id'] ?? null) ? $clientRow['client_id'] : '';
                                                if ($optionClientId === '') {
                                                    continue;
                                                }
                                                $optionClientName = is_string($clientRow['client_name'] ?? null) ? $clientRow['client_name'] : '';
                                                echo " <option value='" . attr($optionClientId) . "'";
                                                if ($optionClientId === $form_client_id) {
                                                    $clientOptionFound = true;
                                                    echo " selected";
                                                }
                                                echo ">" . text($optionClientName !== '' ? $optionClientName : $optionClientId) . "</option>\n";
                                            }
                                            // A filtered client id may no longer exist in oauth_clients
                                            // (deleted/decommissioned integration reached via a saved URL).
                                            // Render it as a selected option so the UI reflects the active
                                            // filter and resubmitting the form preserves it.
                                            if ($form_client_id !== '' && !$clientOptionFound) {
                                                echo " <option value='" . attr($form_client_id) . "' selected>"
                                                    . text($form_client_id) . " (" . xlt('unregistered') . ")</option>\n";
                                            }
                                            ?>
                                        </select>
                                    </div>
                                    <?php
                                    $eventname = $_GET['eventname'] ?? '';
                                    $res = sqlStatement("select distinct event from log order by event ASC");
                                    $ename_list = [];
                                    $j = 0;
                                    while ($erow = sqlFetchArray($res)) {
                                        if (!trim((string) $erow['event'])) {
                                            continue;
                                        }
                                        $data = explode('-', (string) $erow['event']);
                                        $data_c = count($data);
                                        $ename = $data[0];
                                        for ($i = 1; $i < ($data_c - 1); $i++) {
                                            $ename .= "-" . $data[$i];
                                        }
                                        $ename_list[$j] = $ename;
                                        $j += 1;
                                    }
                                    $res1 = sqlStatement("select distinct event from extended_log order by event ASC");
                                    while ($row = sqlFetchArray($res1)) {
                                        if (!trim((string) $row['event'])) {
                                            continue;
                                        }
                                        $new_event = explode('-', (string) $row['event']);
                                        $no = count($new_event);
                                        $events = $new_event[0];
                                        for ($i = 1; $i < ($no - 1); $i++) {
                                            $events .= "-" . $new_event[$i];
                                        }
                                        if ($events === "disclosure") {
                                            $ename_list[$j] = $events;
                                        }

                                        $j += 1;
                                    }
                                    $ename_list = array_unique($ename_list);
                                    $ename_list = array_merge($ename_list);
                                    $ecount = count($ename_list);
                                    ?>
                                    <label class="col-sm-1 col-form-label" for="form_user"><?php echo xlt('Name of Events'); ?>:</label>
                                    <div class="col-sm-3">
                                        <select name='eventname' id='eventname' class='form-control' onchange='eventTypeChange(this.options[this.selectedIndex].value);'>
                                            <?php
                                            echo " <option value=''>" . xlt('All') . "</option>\n";
                                            for ($k = 0; $k < $ecount; $k++) {
                                                echo " <option value='" . attr($ename_list[$k]) . "'";
                                                if ($ename_list[$k] == $eventname && $ename_list[$k] != "") {
                                                    echo " selected";
                                                }
                                                echo ">" . text($ename_list[$k]);
                                                echo "</option>\n";
                                            }
                                            ?>
                                        </select>
                                    </div>
                                    <label class="col-sm-1 col-form-label" for="type_event"><?php echo xlt('Type of Events'); ?>:</label>
                                    <div class="col-sm-3">
                                        <?php
                                        $type_event = $_GET['type_event'] ?? '';
                                        $event_types = ["select", "update", "insert", "delete", "replace"];
                                        $lcount = count($event_types);
                                        if ($eventname == "disclosure") {
                                            echo "<select name='type_event' id='type_event' class='form-control' disabled='disabled'>\n";
                                            echo " <option value=''>" . xlt('All') . "</option>\n";
                                            echo "</option>\n";
                                        } else {
                                            echo "<select name='type_event' id='type_event' class='form-control'>\n";
                                        }
                                        echo " <option value=''>" . xlt('All') . "</option>\n";
                                        for ($k = 0; $k < $lcount; $k++) {
                                            echo " <option value='" . attr($event_types[$k]) . "'";
                                            if ($event_types[$k] == $type_event && $event_types[$k] != "") {
                                                echo " selected";
                                            }

                                            echo ">" . text(preg_replace('/^select$/', 'Query', $event_types[$k])); // Convert select to Query for MU2 requirement
                                            echo "</option>\n";
                                        }
                                        echo "</select>";
                                        ?>
                                    </div>
                                </div>
                                <input type="hidden" name="event" value="<?php echo attr($event ?? ''); ?>" />
                                <div class="btn-group" role="group">
                                    <a href="javascript:document.theform.submit();" class="btn btn-secondary btn-save"><?php echo xlt('Submit'); ?></a>
                                </div>
                            </form>
                            <?php if (!(!empty($_GET['show']) && ($_GET['show'] = 'show') && $start_date && $end_date && ($err_message !== 1))) { ?>
                                <?php if (empty($_GET['show']) || ($_GET['show'] != 'show')) { ?>
                                    <div class="alert alert-info">
                                        <?php echo xlt("Click the Submit button to display the main log"); ?>
                                    </div>
                                <?php } ?>
                            <?php } else { ?>
                                <div class="table-responsive">
                                    <table class="table table-hover table-striped">
                                        <thead>
                                        <tr>
                                            <th id="sortby_date" class="sortby" title="<?php echo xla('Sort by date/time'); ?>"><?php echo xlt('Date'); ?></th>
                                            <th id="sortby_event" class="sortby" title="<?php echo xla('Sort by Event'); ?>"><?php echo xlt('Event'); ?></th>
                                            <th id="sortby_category" class="sortby" title="<?php echo xla('Sort by Category'); ?>"><?php echo xlt('Category'); ?></th>
                                            <th id="sortby_user" class="sortby" title="<?php echo xla('Sort by User'); ?>"><?php echo xlt('User'); ?></th>
                                            <th id="sortby_cuser" class="sortby" title="<?php echo xla('Sort by Crt User'); ?>"><?php echo xlt('Certificate User'); ?></th>
                                            <th id="sortby_group" class="sortby" title="<?php echo xla('Sort by Group'); ?>"><?php echo xlt('Group'); ?></th>
                                            <th id="sortby_pid" class="sortby" title="<?php echo xla('Sort by PatientID'); ?>"><?php echo xlt('Patient ID'); ?></th>
                                            <th id="sortby_success" class="sortby" title="<?php echo xla('Sort by Success'); ?>"><?php echo xlt('Success'); ?></th>
                                            <th title="<?php echo xla('API logging'); ?>"><?php echo xlt('API logging'); ?></th>
                                            <th id="sortby_comments" class="sortby" title="<?php echo xla('Sort by Comments'); ?>"><?php echo xlt('Comments'); ?></th>
                                        </tr>
                                        </thead>
                                        <tbody
                                        <?php
                                        ?>
                                        <input type="hidden" name="event" value="<?php echo attr($eventname) . "-" . attr($type_event) ?>" />
                                        <?php
                                        $tevent = "";
                                        $gev = "";
                                        if ($eventname != "" && $type_event != "") {
                                            $getevent = $eventname . "-" . $type_event;
                                        }

                                        if (($eventname == "") && ($type_event != "")) {
                                            $tevent = $type_event;
                                        } elseif ($type_event == "" && $eventname != "") {
                                            $gev = $eventname;
                                        } elseif ($eventname == "") {
                                            $gev = "";
                                        } else {
                                            $gev = $getevent;
                                        }

                                        if ($ret = EventAuditLogger::getInstance()->getEvents(['sdate' => $start_date, 'edate' => $end_date, 'user' => $form_user, 'patient' => $form_pid, 'sortby' => $_GET['sortby'], 'levent' => $gev, 'tevent' => $tevent, 'direction' => $_GET['direction'], 'client_id' => $form_client_id])) {
                                            // Set up crypto object (object will increase performance since caches used keys)
                                            $cryptoGen = ServiceContainer::getCrypto();
                                            $mayRevealLoggedSsn = AclMain::aclCheckCore('admin', 'users');

                                            while ($iter = sqlFetchArray($ret)) {
                                                if (empty($iter['id'])) {
                                                    // skip empty log items (this means they were deleted and will show up as deleted in the audit log tamper script)
                                                    continue;
                                                }

                                                // translate comments
                                                $patterns = ['/^success/', '/^failure/', '/ encounter/'];
                                                $replace = [xl('success'), xl('failure'), sprintf(' %s', xl('encounter'))];

                                                // Note: new data no longer written encrypted. Kept for compatibility. See #12118+12120.
                                                $commentEncrStatus = !empty($iter['encrypt']) ? $iter['encrypt'] : "No";
                                                $encryptVersion = !empty($iter['version']) ? $iter['version'] : 0;

                                                // Decrypt comment data if encrypted
                                                if ($commentEncrStatus == "Yes") {
                                                    if ($encryptVersion === 0) {
                                                        // The old mcrypt method is no longer supported
                                                        $trans_comments = xl("Unable to decrypt these comments since the PHP mycrypt module is no longer available.");
                                                    } else {
                                                        // For v1/v2, prepend version prefix. For v3+, data already has it.
                                                        $encryptVersionInt = is_numeric($encryptVersion) ? (int) $encryptVersion : 0;
                                                        $iterComments = is_string($iter["comments"]) ? $iter["comments"] : '';
                                                        $comments = $encryptVersionInt < 3
                                                            ? KeyVersion::from($encryptVersionInt)->toPaddedString() . $iterComments
                                                            : $iterComments;
                                                        try {
                                                            $trans_comments = $cryptoGen->decryptFromDatabase($comments);
                                                            $trans_comments = preg_replace($patterns, $replace, $trans_comments);
                                                        } catch (CryptoGenException) {
                                                            $trans_comments = xl("Unable to decrypt these comments since decryption failed.");
                                                        }
                                                    }
                                                } else {
                                                    // base64 decode if applicable (note the $encryptVersion is a misnomer here, we have added in base64 encoding
                                                    //  of comments in OpenEMR 6.0.0 and greater when the comments are not encrypted since they hold binary (uuid) elements)
                                                    if ($encryptVersion >= 4) {
                                                        $iter["comments"] = \OpenEMR\Common\Utils\LenientBase64::decode(is_string($iter["comments"]) ? $iter["comments"] : '');
                                                    }
                                                    $trans_comments = preg_replace($patterns, $replace, is_string($iter["comments"]) ? $iter["comments"] : '');
                                                }
                                                if (is_string($trans_comments)) {
                                                    $trans_comments = \OpenEMR\Common\Logging\AuditBindRedactor::reveal(
                                                        $trans_comments,
                                                        $cryptoGen,
                                                        $mayRevealLoggedSsn
                                                    );
                                                }
                                                ?>
                                                <tr>
                                                    <td><?php echo text(DateFormatterUtils::oeFormatDateTime($iter["date"], 'global', true)); ?></td>
                                                    <td><?php echo text(preg_replace('/select$/', 'Query', is_string($iter["event"]) ? $iter["event"] : '')); // Convert select term to Query for MU2 requirements ?></td>
                                                    <td><?php echo text($iter["category"]); ?></td>
                                                    <td><?php echo text($iter["user"]); ?></td>
                                                    <td><?php echo text($iter["crt_user"]); ?></td>
                                                    <td><?php echo text($iter["groupname"]); ?></td>
                                                    <td><?php echo text($iter["patient_id"]); ?></td>
                                                    <td><?php echo text($iter["success"]); ?></td>
                                                    <?php if (!empty($iter["ip_address"])) {
                                                        // prefer the registered client name; fall back to the raw client id for
                                                        // clients registered before the client_id column existed or since deleted
                                                        $apiClientName = $iter["client_name"] ?? null;
                                                        $apiClientId = $iter["client_id"] ?? null;
                                                        $apiClient = is_string($apiClientName) ? $apiClientName : '';
                                                        if ($apiClient === '') {
                                                            $apiClient = is_string($apiClientId) ? $apiClientId : '';
                                                        }
                                                        ?>
                                                        <td><?php echo text($iter["ip_address"]) . ", " . text($iter["method"]) . ", " . text($iter["request"]) . ($apiClient !== '' ? ", " . xlt('client') . ": " . text($apiClient) : ""); ?></td>
                                                    <?php } else { ?>
                                                        <td></td>
                                                    <?php } ?>
                                                    <td><?php
                                                        // Convert select term to Query for MU2 requirements
                                                        // Also using mb_convert_encoding to change binary stuff (uuid) to just be '?' characters
                                                        echo nl2br(text(preg_replace('/^select/i', 'Query', mb_convert_encoding($trans_comments, 'UTF-8', 'UTF-8'))));
                                                    ?>
                                                    </td>
                                                </tr>

                                                <?php
                                            }
                                        }

                                        // Disclosures live in extended_log, which has no API client
                                        // attribution -- they are recorded via the UI disclosure feature,
                                        // never by an API client. When filtering by API client, skip them
                                        // rather than mixing unfiltered rows into a filtered view.
                                        if ((($eventname == "disclosure") || ($gev == "")) && $form_client_id === '') {
                                            $eventname = "disclosure";
                                            if ($ret = EventAuditLogger::getInstance()->getEvents(['sdate' => $start_date, 'edate' => $end_date, 'user' => $form_user, 'patient' => $form_pid, 'sortby' => $_GET['sortby'], 'event' => $eventname])) {
                                                while ($iter = sqlFetchArray($ret)) {
                                                    $comments = xl('Recipient Name') . ":" . $iter["recipient"] . ";" . xl('Disclosure Info') . ":" . $iter["description"];
                                                    ?>
                                                    <tr>
                                                        <td><?php echo text(DateFormatterUtils::oeFormatDateTime($iter["date"], 'global', true)); ?></td>
                                                        <td><?php echo xlt($iter["event"]); ?></td>
                                                        <td><?php echo xlt($iter["category"] ?? ''); ?></td>
                                                        <td><?php echo text($iter["user"]); ?></td>
                                                        <td><?php echo text($iter["crt_user"] ?? ''); ?></td>
                                                        <td><?php echo text($iter["groupname"] ?? ''); ?></td>
                                                        <td><?php echo text($iter["patient_id"]); ?></td>
                                                        <td><?php echo text($iter["success"] ?? ''); ?></td>
                                                        <td></td>
                                                        <td><?php echo text($comments); ?></td>
                                                    </tr>
                                                    <?php
                                                }
                                            }
                                        }
                                        ?>
                                    </table>
                                </div>
                            <?php } ?>
                        </div>
                    </div>
                </div>
            </div><!--end of main log div-->
        </div>
        <div class="row oe-display" id="other-logs-div">
            <div class="col-sm-12">
                <div class="jumbotron jumbotron-fluid py-3">
                    <div class="col-sm-12 col-md-12 col-lg-12">
                        <div class="col-lg">
                            <h3 class="text-center"><?php echo xlt('Other Logs'); ?></h3>
                            <div class="btn-group">
                                <a href='#' id='view-billing-log-link' class='btn btn-secondary' title='<?php echo xla('See messages from the last set of generated claims'); ?>'><?php echo xlt('Billing Log'); ?></a>
                                <a href='#' id='view-couchdb-log-link' class='btn btn-secondary' title='<?php echo xla('See couchdb error log'); ?>'><?php echo xlt('CouchDB Error Log'); ?></a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div><!--end of others log div-->

        <script>
            // jQuery stuff to make the page a little easier to use
            $(function () {
                $("#other-logs-div").hide();
                $("#main-log-li").click(function () {
                    $("#main-log-div").show(250);
                    $("#other-logs-div").hide(250);
                    $("#main-log-li").addClass("active");
                    $("#others-log-li").removeClass("active");
                });

                $("#others-log-li").click(function () {
                    $("#other-logs-div").show(250);
                    $("#main-log-div").hide(250);
                    $("#others-log-li").addClass("active");
                    $("#main-log-li").removeClass("active");
                });

                // billing log modal
                $("#view-billing-log-link").click(function () {
                    top.restoreSession();
                    dlgopen('../billing/customize_log.php', '_blank', 500, 400);
                });
                // couchdb log modal
                $("#view-couchdb-log-link").click(function () {
                    top.restoreSession();
                    dlgopen('../couchdb/couchdb_log.php', '_blank', 500, 400);
                });

                // click-able column headers to sort the list
                $('.sortby')
                $("#sortby_date").click(function () {
                    set_sort_direction();
                    $("#sortby").val("date");
                    $("#theform").submit();
                });
                $("#sortby_event").click(function () {
                    set_sort_direction();
                    $("#sortby").val("event");
                    $("#theform").submit();
                });
                $("#sortby_category").click(function () {
                    set_sort_direction();
                    $("#sortby").val("category");
                    $("#theform").submit();
                });
                $("#sortby_user").click(function () {
                    set_sort_direction();
                    $("#sortby").val("user");
                    $("#theform").submit();
                });
                $("#sortby_cuser").click(function () {
                    set_sort_direction();
                    $("#sortby").val("user");
                    $("#theform").submit();
                });
                $("#sortby_group").click(function () {
                    set_sort_direction();
                    $("#sortby").val("groupname");
                    $("#theform").submit();
                });
                $("#sortby_pid").click(function () {
                    set_sort_direction();
                    $("#sortby").val("patient_id");
                    $("#theform").submit();
                });
                $("#sortby_success").click(function () {
                    set_sort_direction();
                    $("#sortby").val("success");
                    $("#theform").submit();
                });
                $("#sortby_comments").click(function () {
                    set_sort_direction();
                    $("#sortby").val("comments");
                    $("#theform").submit();
                });

                $('.datetimepicker').datetimepicker({
                    <?php $datetimepicker_timepicker = true; ?>
                    <?php $datetimepicker_showseconds = false; ?>
                    <?php $datetimepicker_formatInput = true; ?>
                    <?php require(OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'); ?>
                    <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
                });
            });

            function set_sort_direction() {
                if ($('#direction').val() == 'asc')
                    $('#direction').val('desc');
                else
                    $('#direction').val('asc');
            }
        </script>

</body>
</html>
