<?php

/**
 * Patient Tracker (Patient Flow Board)
 *
 * This program displays the information entered in the Calendar program ,
 * allowing the user to change status and view those changed here and in the Calendar
 * Will allow the collection of length of time spent in each status
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @author  Terry Hill <terry@lilysystems.com>
 * @author  Brady Miller <brady.g.miller@gmail.com>
 * @author  Ray Magauran <magauran@medexbank.com>
 * @author  Sherwin Gaddis <sherwingaddis@gmail.com>
 * @author  Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2015-2017 Terry Hill <terry@lillysystems.com>
 * @copyright Copyright (c) 2017-2021 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017 Ray Magauran <magauran@medexbank.com>
 * @copyright Copyright (c) 2025 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc.
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once "../globals.php";
require_once "$srcdir/options.inc.php";
require_once "$srcdir/patient_tracker.inc.php";
require_once "$srcdir/MedEx/API.php";
require_once \OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/SignatureIF.php';

use ESign\SignatureIF;
use OpenEMR\Appointment\FlowBoard\FlowBoardChange;
use OpenEMR\Appointment\FlowBoard\FlowBoardChangeEndpoint;
use OpenEMR\Appointment\FlowBoard\FlowBoardFilters;
use OpenEMR\Appointment\FlowBoard\LegacyFlowBoardStore;
use OpenEMR\Appointment\VisitList\VisitListFlowBoard;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Utils\DateFormatterUtils;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
if (!empty($_POST)) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
}

// A status or room change from the board's menus (library/js/flowBoard.js).
if (CurrentRequest::get()->request->has('flb_change')) {
    if (!AclMain::aclCheckCore('patients', 'appt', '', ['write', 'wsome'])) {
        AccessDeniedHelper::deny('Flow Board change: patients/appt write required');
    }
    require_once OEGlobalsBag::getInstance()->getSrcDir() . '/encounter_events.inc.php';
    $flowBoardUser = $session->get('authUser');
    (new FlowBoardChangeEndpoint(new FlowBoardChange(
        new LegacyFlowBoardStore(todaysEncounterCheck(...)),
        OEGlobalsBag::getInstance()->getInt('auto_create_new_encounters') !== 0,
        ServiceContainer::getClock()
    )))->respond(CurrentRequest::get(), is_string($flowBoardUser) ? $flowBoardUser : '')->send();
    exit();
}

// These settings are sticky user preferences linked to a given page.
// mdsupport - user_settings prefix
$uspfx = substr(__FILE__, strlen((string) $webserver_root)) . '.';
$setting_new_window = prevSetting($uspfx, 'setting_new_window', 'setting_new_window', ' ');
// flow board and recall board share bootstrap settings:
$setting_bootstrap_submenu = prevSetting('', 'setting_bootstrap_submenu', 'setting_bootstrap_submenu', ' ');
$setting_selectors = prevSetting($uspfx, 'setting_selectors', 'setting_selectors', 'block');
$form_apptcat = prevSetting($uspfx, 'form_apptcat', 'form_apptcat', '');
$form_apptstatus = prevSetting($uspfx, 'form_apptstatus', 'form_apptstatus', '');
$facility = prevSetting($uspfx, 'form_facility', 'form_facility', '');
$provider = prevSetting($uspfx, 'form_provider', 'form_provider', $session->get('authUserID'));

if (
    ($_POST['setting_new_window'] ?? '') ||
    ($_POST['setting_bootstrap_submenu'] ?? '') ||
    ($_POST['setting_selectors'] ?? '')
) {
    // These are not form elements. We only ever change them via ajax, so exit now.
    exit();
}

//set default start date of flow board to value based on globals
if (!OEGlobalsBag::getInstance()->getBoolean('ptkr_date_range')) {
    $from_date = date('Y-m-d');
} elseif (!is_null($_REQUEST['form_from_date'] ?? null)) {
    $rawFromDate = $_REQUEST['form_from_date'];
    $from_date = DateToYYYYMMDD(is_string($rawFromDate) ? strip_tags($rawFromDate) : '');
} elseif ((OEGlobalsBag::getInstance()->get('ptkr_start_date')) == 'D0') {
    $from_date = date('Y-m-d');
} elseif ((OEGlobalsBag::getInstance()->get('ptkr_start_date')) == 'B0') {
    if (date('w') == OEGlobalsBag::getInstance()->get('first_day_week')) {
        //today is the first day of the week
        $from_date = date('Y-m-d');
    } elseif (OEGlobalsBag::getInstance()->get('first_day_week') == 0) {
        //Sunday
        $from_date = date('Y-m-d', strtotime('previous sunday'));
    } elseif (OEGlobalsBag::getInstance()->get('first_day_week') == 1) {
        //Monday
        $from_date = date('Y-m-d', strtotime('previous monday'));
    } elseif (OEGlobalsBag::getInstance()->get('first_day_week') == 6) {
        //Saturday
        $from_date = date('Y-m-d', strtotime('previous saturday'));
    } else {
        $from_date = date('Y-m-d');
    }
} else {
    //shouldn't be able to get here...
    $from_date = date('Y-m-d');
}

//set default end date of flow board to value based on globals
if (OEGlobalsBag::getInstance()->getBoolean('ptkr_date_range')) {
    if (str_starts_with((string) OEGlobalsBag::getInstance()->get('ptkr_end_date'), 'Y')) {
        $ptkr_time = substr((string) OEGlobalsBag::getInstance()->get('ptkr_end_date'), 1, 1);
        $ptkr_future_time = mktime(0, 0, 0, date('m'), date('d'), date('Y') + $ptkr_time);
    } elseif (str_starts_with((string) OEGlobalsBag::getInstance()->get('ptkr_end_date'), 'M')) {
        $ptkr_time = substr((string) OEGlobalsBag::getInstance()->get('ptkr_end_date'), 1, 1);
        $ptkr_future_time = mktime(0, 0, 0, date('m') + $ptkr_time, date('d'), date('Y'));
    } elseif (str_starts_with((string) OEGlobalsBag::getInstance()->get('ptkr_end_date'), 'D')) {
        $ptkr_time = substr((string) OEGlobalsBag::getInstance()->get('ptkr_end_date'), 1, 1);
        $ptkr_future_time = mktime(0, 0, 0, date('m'), date('d') + $ptkr_time, date('Y'));
    }

    $to_date = date('Y-m-d', $ptkr_future_time);
    $rawToDate = $_REQUEST['form_to_date'] ?? null;
    $to_date = is_string($rawToDate) ? DateToYYYYMMDD(strip_tags($rawToDate)) : $to_date;
} else {
    $to_date = date('Y-m-d');
}

$rawPatientName = $_POST['form_patient_name'] ?? null;
$form_patient_name = is_string($rawPatientName) ? strip_tags($rawPatientName) : null;
$rawPatientId = $_POST['form_patient_id'] ?? null;
$form_patient_id = is_string($rawPatientId) ? strip_tags($rawPatientId) : null;


$lres = sqlStatement("SELECT option_id, title FROM list_options WHERE list_id = ? AND activity=1", ['apptstat']);
while ($lrow = sqlFetchArray($lres)) {
    // if exists, remove the legend character
    if ($lrow['title'][1] == ' ') {
        $splitTitle = explode(' ', (string) $lrow['title']);
        array_shift($splitTitle);
        $title = implode(' ', $splitTitle);
    } else {
        $title = $lrow['title'];
    }
    $statuses_list[$lrow['option_id']] = $title;
}

if (OEGlobalsBag::getInstance()->getBoolean('medex_enable')) {
    $query2 = "SELECT * FROM medex_icons";
    $iconed = sqlStatement($query2);
    while ($icon = sqlFetchArray($iconed)) {
        $icons[$icon['msg_type']][$icon['msg_status']]['html'] = $icon['i_html'];
    }
    $MedEx = new MedExApi\MedEx('MedExBank.com');
    $sql = "SELECT * FROM medex_prefs LIMIT 1";
    $preferences = sqlStatement($sql);
    $prefs = sqlFetchArray($preferences);
    $results = json_decode((string) $prefs['status'], true);
    $logged_in = $results;
    $logged_in = $results;
    $current_events = !empty($logged_in['token']) ? xlt("On-line") : xlt("Currently off-line");
}

if (!($_REQUEST['flb_table'] ?? null)) {
    ?>
<!DOCTYPE html>
<html>
<head>
    <meta name="author" content="OpenEMR: MedExBank" />
    <?php Header::setupHeader(['datetime-picker', 'opener']); ?>
    <title><?php echo xlt('Flow Board'); ?></title>
    <script>
        <?php require_once "$srcdir/restoreSession.php"; ?>
    </script>

    <?php if ($session->get('language_direction') === "rtl") { ?>
      <link rel="stylesheet" href="<?php echo OEGlobalsBag::getInstance()->getKernel()->getThemesRelative(); ?>/misc/rtl_bootstrap_navbar.css?v=<?php echo OEGlobalsBag::getInstance()->get('v_js_includes'); ?>" />
    <?php } else { ?>
      <link rel="stylesheet" href="<?php echo OEGlobalsBag::getInstance()->getKernel()->getThemesRelative(); ?>/misc/bootstrap_navbar.css?v=<?php echo OEGlobalsBag::getInstance()->get('v_js_includes'); ?>" />
    <?php } ?>

    <script src="<?php echo OEGlobalsBag::getInstance()->getWebRoot(); ?>/interface/main/messages/js/reminder_appts.js?v=<?php echo $v_js_includes; ?>"></script>
</head>

<body>
    <?php
    if ((OEGlobalsBag::getInstance()->getBoolean('medex_enable')) && (empty($_REQUEST['nomenu']))) {
        $logged_in = $MedEx->login();
        $MedEx->display->navigation($logged_in);
    }
    ?>
    <div class="container-fluid mt-3">
        <div id="flb_selectors" style="display:<?php echo attr($setting_selectors); ?>;">
            <div class="jumbotron p-3 mb-3">
                <div class="showRFlow text-center" id="show_flows" name="kiosk_hide">
                    <div name="div_response" id="div_response" class="nodisplay"></div>
                    <?php echo ServiceContainer::getTwig()->render('patient_tracker/filters.html.twig', ['filters' => FlowBoardFilters::load(CurrentRequest::get()->request, OEGlobalsBag::getInstance()->getBoolean('enable_group_therapy')), 'dateRange' => OEGlobalsBag::getInstance()->getBoolean('ptkr_date_range'), 'fromDate' => oeFormatShortDate($from_date), 'toDate' => oeFormatShortDate($to_date), 'patientName' => $form_patient_name ?? '', 'patientId' => $form_patient_id ?? '', 'kiosk' => CurrentRequest::get()->request->getString('kiosk'), 'medex' => OEGlobalsBag::getInstance()->getBoolean('medex_enable'), 'medexOnline' => is_array($logged_in ?? null) && is_string($logged_in['token'] ?? null) && $logged_in['token'] !== '']); ?>
                </div>
            </div>
        </div>
    <div class="row-fluid">
        <div class="col-md-12">
            <div class="text-center row mx-auto divTable">
                <div class="col-sm-12" id="loader">
                    <div class="spinner-border" role="status">
                        <span class="sr-only"><?php echo xlt('Loading data'); ?>...</span>
                    </div>
                    <h2><?php echo xlt('Loading data'); ?>...</h2>
                </div>
                <div id="flb_table" name="flb_table" class="w-100">
            <?php
} else {
    //end of if !$_REQUEST['flb_table'] - this is the table we fetch via ajax during a refreshMe() call
    // get all appts for date range and refine view client side.  very fast...
    $appointments = [];
    $datetime = date("Y-m-d H:i:s");
    $appointments = fetch_Patient_Tracker_Events($from_date, $to_date, $provider, $facility, $form_apptstatus, $form_apptcat, $form_patient_name, $form_patient_id);
    $appointments = sortAppointments($appointments, 'date');
    $appointments = (new VisitListFlowBoard())->arrange(is_array($appointments) ? $appointments : [], OEGlobalsBag::getInstance()->getInt('time_display_format') === 1);
    // Status and room titles for the rows, looked up once each.
    $listTitles = [];
    $listTitle = static function (string $list, mixed $option) use (&$listTitles) {
        if (!is_string($option)) {
            return getListItemTitle($list, $option);
        }
        return $listTitles[$list][$option] ??= getListItemTitle($list, $option);
    };
    $when = ['showOrder' => array_any($appointments, static fn(array $row): bool => isset($row['visit_list']))];
    //grouping of the count of every status
    $appointments_status = getApptStatus($appointments);

    // Show the lock icon only when the encounter column is visible AND the
    // esign-lock feature is enabled.
    $collectLockedEncounters = OEGlobalsBag::getInstance()->getBoolean('ptkr_show_encounter')
        && OEGlobalsBag::getInstance()->getBoolean('lock_esign_all');
    $chk_prov = [];  // list of providers with appointments
    $encounterIds = [];
    // Scan appointments for additional info
    foreach ($appointments as $apt) {
        $chk_prov[$apt['uprovider_id']] = $apt['ulname'] . ', ' . $apt['ufname'] . ' ' . $apt['umname'];
        if ($collectLockedEncounters) {
            $encValue = $apt['encounter'] ?? null;
            if (is_numeric($encValue) && (int)$encValue !== 0) {
                $encounterIds[(int)$encValue] = true;
            }
        }
    }

    // Batch-load locked encounter ids so the per-row lock-icon check doesn't
    // issue a query per appointment.
    $lockedEncounters = [];
    if ($collectLockedEncounters && count($encounterIds) > 0) {
        $ids = array_keys($encounterIds);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $lockQuery = "SELECT DISTINCT tid FROM esign_signatures "
            . "WHERE `table` = 'form_encounter' AND is_lock = ? AND tid IN ($placeholders)";
        $lockParams = array_merge([SignatureIF::ESIGN_LOCK], $ids);
        foreach (QueryUtils::fetchRecords($lockQuery, $lockParams) as $lockRow) {
            $tid = $lockRow['tid'] ?? null;
            if (is_numeric($tid)) {
                $lockedEncounters[(int)$tid] = true;
            }
        }
    }
    ?>
                <div class="col-sm-12 text-center m-1">
                <div class=" d-sm-block">
                    <span id="status_summary">
                        <?php
                        $statuses_output = "<span class='text badge badge-light'><em>" . xlt('Total patients') . ':</em> ' . text($appointments_status['count_all']) . "</span>";
                        unset($appointments_status['count_all']);
                        foreach ($appointments_status as $status_symbol => $count) {
                            $statuses_output .= " | <span><em>" . text(xl_list_label($statuses_list[$status_symbol])) . ":</em> <span class='badge badge-light'>" . text($count) . "</span></span>";
                        }
                        echo $statuses_output;
                        ?>
                    </span>
                </div>
                <div id="pull_kiosk_right" class="text-right">
                    <span class="fa-stack fa-lg" id="flb_caret" onclick="toggleSelectors();" title="<?php echo xla('Show/Hide the Selection Area'); ?>" style="color:<?php echo $color = ($setting_selectors == 'none') ? 'var(--danger)' : 'var(--black)'; ?>;">
                        <i class="far fa-square fa-stack-2x"></i>
                        <i id="print_caret" class='fa fa-caret-<?php echo $caret = ($setting_selectors == 'none') ? 'down' : 'up'; ?> fa-stack-1x'></i>
                    </span>

                    <span class="flb-updated small text-muted mr-2"><?php echo xlt('Updated') . ' ' . text(DateFormatterUtils::oeFormatTime(date('H:i'))); ?></span>
                    <a class="btn btn-primary btn-sm flb-tool btn-setting" data-toggle="collapse" href="#collapseSetting">
                        <?php echo xlt('Setting'); ?>
                    </a>
                    <a class='btn btn-primary btn-sm flb-tool btn-refresh' id='refreshme'><?php echo xlt('Refresh'); ?></a>
                    <a class='btn btn-primary btn-sm flb-tool btn-print' onclick="print_FLB();"> <?php echo xlt('Print'); ?></a>
                    <a class='btn btn-primary btn-sm flb-tool' onclick="kiosk_FLB();"> <?php echo xlt('Kiosk'); ?></a>
                    <div class="collapse mt-2 mb-2" id="collapseSetting">
                        <input type='checkbox' name='setting_new_window' id='setting_new_window' value='<?php echo attr($setting_new_window); ?>' <?php echo attr($setting_new_window); ?> />
                        <?php echo xlt('Open Patient in New Window'); ?>
                    </div>
                </div>
            </div>

                    <div class="table-responsive mt-3">
                    <table class="table table-sm table-bordered">
                    <?php echo ServiceContainer::getTwig()->render('patient_tracker/table_head.html.twig', $when + ['showPid' => OEGlobalsBag::getInstance()->getBoolean('ptkr_show_pid'), 'showReason' => OEGlobalsBag::getInstance()->getBoolean('ptkr_visit_reason'), 'showEncounter' => OEGlobalsBag::getInstance()->getBoolean('ptkr_show_encounter'), 'showProvider' => count($chk_prov) > 1, 'showStaff' => OEGlobalsBag::getInstance()->getBoolean('ptkr_show_staff'), 'drugScreen' => OEGlobalsBag::getInstance()->getBoolean('drug_screen') && CurrentRequest::get()->request->getString('kiosk') !== '1', 'fromDate' => oeFormatShortDate($from_date), 'toDate' => oeFormatShortDate($to_date)]); ?>
                    <tbody>
                    <?php
                    $prev_appt_date_time = "";
                    foreach ($appointments as $appointment) {
                        // Collect appt date and set up squashed date for use below
                        $date_appt = $appointment['pc_eventDate'];
                        $date_squash = str_replace("-", "", $date_appt);
                        if (empty($appointment['room']) && ($logged_in ?? null) && ($setting_bootstrap_submenu != 'hide')) {
                            //Patient has not arrived yet, display MedEx Reminder info
                            //one icon per type of response.
                            //If there was a SMS dialog, display it as a mouseover/title
                            //Display date received also as mouseover title.
                            $other_title = '';
                            $title = '';
                            $icon2_here = '';
                            $icon_here = [];
                            $icon_extra = '';
                            $prog_text = '';
                            $FINAL = '';
                            $icon_4_CALL = '';

                            $query = "SELECT * FROM medex_outgoing WHERE msg_pc_eid =? ORDER BY medex_uid asc";
                            $myMedEx = sqlStatement($query, [$appointment['eid']]);
                            /**
                             * Each row for this pc_eid in the medex_outgoing table represents an event.
                             * Every event is recorded in $prog_text.
                             * A modality is represented by an icon (eg mail icon, phone icon, text icon).
                             * The state of the Modality is represented by the color of the icon:
                             *      CONFIRMED       =   green
                             *      READ            =   blue
                             *      FAILED          =   pink
                             *      SENT/in process =   yellow
                             *      SCHEDULED       =   white
                             * Icons are displayed in their highest state.
                             */
                            while ($row = sqlFetchArray($myMedEx)) {
                                // Need to convert $row['msg_date'] to localtime (stored as GMT) & then oeFormatShortDate it.
                                // I believe there is a new GLOBAL for server timezone???  If so, it will be easy.
                                // If not we need to import it from Medex through medex_preferences.  It should really be in openEMR though.
                                // Delete when we figure this out.
                                $other_title = '';
                                $msg_type = text($row['msg_type']);
                                /** @var array<string, array{html: string}> $msgTypeIcons */
                                $msgTypeIcons = $icons[$msg_type] ?? []; // @phpstan-ignore offsetAccess.nonOffsetAccessible
                                $apptMsgData = $appointment[$msg_type] ?? [];
                                $apptStage = is_array($apptMsgData) && is_string($apptMsgData['stage'] ?? null) ? $apptMsgData['stage'] : '';
                                if (!empty($row['msg_extra_text'])) {
                                    $local = attr($row['msg_extra_text']) . " |";
                                }
                                $prog_text .= attr(oeFormatShortDate($row['msg_date'])) . " :: " . attr($row['msg_type']) . " : " . attr($row['msg_reply']) . " | " . $local . " |";

                                if ($row['msg_reply'] == 'Other') {
                                    $other_title .= $row['msg_extra_text'] . "\n";
                                    $icon_extra .= str_replace(
                                        "EXTRA",
                                        attr(oeFormatShortDate($row['msg_date'])) . "\n" . xla('Patient Message') . ":\n" . attr($row['msg_extra_text']) . "\n",
                                        $msgTypeIcons['EXTRA']['html']
                                    );
                                    continue;
                                } elseif ($row['msg_reply'] == 'CANCELLED') {
                                    $appointment[$msg_type]['stage'] = "CANCELLED"; // @phpstan-ignore offsetAccess.nonOffsetAccessible
                                    $icon_here[$msg_type] = '';
                                } elseif ($row['msg_reply'] == "FAILED") {
                                    $appointment[$msg_type]['stage'] = "FAILED"; // @phpstan-ignore offsetAccess.nonOffsetAccessible
                                    $icon_here[$msg_type] = $msgTypeIcons['FAILED']['html'];
                                } elseif (($row['msg_reply'] == "CONFIRMED") || ($apptStage == "CONFIRMED")) {
                                    $appointment[$msg_type]['stage'] = "CONFIRMED"; // @phpstan-ignore offsetAccess.nonOffsetAccessible
                                    $icon_here[$msg_type]  = $msgTypeIcons['CONFIRMED']['html'];
                                } elseif (($row['msg_reply'] == "READ") || ($apptStage == "READ")) {
                                    $appointment[$msg_type]['stage'] = "READ"; // @phpstan-ignore offsetAccess.nonOffsetAccessible
                                    $icon_here[$msg_type] = $msgTypeIcons['READ']['html'];
                                } elseif (($row['msg_reply'] == "SENT") || ($apptStage == "SENT")) {
                                    $appointment[$msg_type]['stage'] = "SENT"; // @phpstan-ignore offsetAccess.nonOffsetAccessible
                                    $icon_here[$msg_type] = $msgTypeIcons['SENT']['html'];
                                } elseif (($row['msg_reply'] == "To Send") || (empty($appointment['stage']))) {
                                    if (
                                        !in_array($apptStage, ["CONFIRMED", "READ", "SENT", "FAILED"])
                                    ) {
                                        $appointment[$msg_type]['stage'] = "QUEUED"; // @phpstan-ignore offsetAccess.nonOffsetAccessible
                                        $icon_here[$msg_type] = $msgTypeIcons['SCHEDULED']['html'];
                                    }
                                }
                                //these are additional icons if present
                                if ($row['msg_reply'] == "CALL") {
                                    $icon_here[$msg_type] = $msgTypeIcons['CALL']['html'];
                                    if (($appointment['allow_sms'] != "NO") && ($appointment['phone_cell'] > '')) {
                                        $icon_4_CALL = "<span class='input-group-addon'
                                                              onclick='SMS_bot(" . attr_js($row['msg_pid']) . ");'>
                                                              <i class='fas fa-sms'></i>
                                                        </span>";
                                    }
                                } elseif ($row['msg_reply'] == "STOP") {
                                    $icon2_here .= $msgTypeIcons['STOP']['html'];
                                } elseif ($row['msg_reply'] == "Other") {
                                    $icon2_here .= $msgTypeIcons['Other']['html'];
                                }
                            }
                            //if pc_apptstatus == '-', update it now to=status
                            if (!empty($other_title)) {
                                $appointment['messages'] = $icon2_here . $icon_extra;
                            }
                        }

                        // Collect variables and do some processing
                        $docname = $chk_prov[$appointment['uprovider_id']];
                        if (strlen($docname) <= 3) {
                            continue;
                        }
                        $ptname = $appointment['lname'] . ', ' . $appointment['fname'] . ' ' . $appointment['mname'];
                        $ptname_short = $appointment['fname'][0] . " " . $appointment['lname'][0];
                        $appt_enc = $appointment['encounter'];
                        $appt_eid = (!empty($appointment['eid'])) ? $appointment['eid'] : $appointment['pc_eid'];
                        $appt_pid = (!empty($appointment['pid'])) ? $appointment['pid'] : $appointment['pc_pid'];
                        if ($appt_pid == 0) {
                            continue; // skip when $appt_pid = 0, since this means it is not a patient specific appt slot
                        }
                        $status = (!empty($appointment['status']) && (!is_numeric($appointment['status']))) ? $appointment['status'] : $appointment['pc_apptstatus'];
                        $appt_room = (!empty($appointment['room'])) ? $appointment['room'] : $appointment['pc_room'];
                        $appt_time = (!empty($appointment['appttime'])) ? $appointment['appttime'] : $appointment['pc_startTime'];
                        $tracker_id = $appointment['id'];
                        // reason for visit
                        if (OEGlobalsBag::getInstance()->getBoolean('ptkr_visit_reason')) {
                            $reason_visit = $appointment['pc_hometext'];
                        }
                        $newarrive = collect_checkin($tracker_id);
                        $newend = collect_checkout($tracker_id);
                        $colorevents = (collectApptStatusSettings($status));
                        $bgcolor = $colorevents['color'];
                        $statalert = $colorevents['time_alert'];
                        // process the time to allow items with a check out status to be displayed
                        if (is_checkout($status) && ((OEGlobalsBag::getInstance()->getInt('checkout_roll_off') > 0) && strlen($form_apptstatus) != 1)) {
                            $to_time = strtotime((string) $newend);
                            $from_time = strtotime($datetime);
                            $display_check_out = round(abs($from_time - $to_time) / 60, 0);
                            if ($display_check_out >= OEGlobalsBag::getInstance()->getInt('checkout_roll_off')) {
                                continue;
                            }
                        }

                        echo '<tr data-apptstatus="' . attr($appointment['pc_apptstatus']) . '"
                            data-apptcat="' . attr($appointment['pc_catid']) . '"
                            data-facility="' . attr($appointment['pc_facility']) . '"
                            data-provider="' . attr($appointment['uprovider_id']) . '"
                            data-pid="' . attr($appointment['pc_pid']) . '"
                            data-pname="' . attr($ptname) . '"
                            class="text-small"
                            style="background-color:#' . attr($bgcolor) . ';" >';
                        echo ServiceContainer::getTwig()->render('patient_tracker/appointment_when.html.twig', ['eventId' => $appt_eid, 'dateSquash' => $date_squash, 'date' => oeFormatShortDate($date_appt), 'dateKey' => $date_appt, 'time' => oeFormatTime($appt_time), 'visitList' => $appointment['visit_list'] ?? null] + $when);

                        if (OEGlobalsBag::getInstance()->getBoolean('ptkr_show_pid')) {
                            ?>
                            <td class="detail text-center" name="kiosk_hide">
                                <?php echo text($appt_pid); ?>
                            </td>
                            <?php
                        }

                        ?>
                        <td class="detail flb-name" name="kiosk_hide">
                            <a href="#" onclick="return topatient(<?php echo attr_js($appt_pid); ?>,<?php echo attr_js($appt_enc); ?>)">
                                <?php echo text($ptname); ?></a>
                        </td>

                        <td class="detail text-center" style="white-space: normal;" name="kiosk_show">
                            <a href="#" onclick="return topatient(<?php echo attr_js($appt_pid); ?>,<?php echo attr_js($appt_enc); ?>)">
                                <?php echo text($ptname_short); ?></a>
                        </td>
                        <?php if (count($chk_prov) > 1) { ?>
                            <td class="detail flb-name flb-provider"><?php echo text($docname); ?></td>
                        <?php } ?>
                        <td class="detail text-left" name="kiosk_hide">
                            <?php echo xlt($appointment['pc_title']); ?>
                        </td>
                        <?php echo ServiceContainer::getTwig()->render('patient_tracker/status_room.html.twig', ['eventId' => $appt_eid, 'dateSquash' => $date_squash, 'repeating' => !empty($appointment['pc_recurrtype']), 'status' => ['value' => $status, 'label' => $listTitle('apptstat', $status)], 'room' => ['value' => $appt_room, 'label' => $listTitle('patient_flow_board_rooms', $appt_room)]]); ?>

                        <!-- reason -->
                        <?php if (OEGlobalsBag::getInstance()->getBoolean('ptkr_visit_reason')) { ?>
                            <td class="detail text-center flb-comment" name="kiosk_hide">
                                <?php echo text($reason_visit) ?>
                            </td>
                        <?php } ?>
                        <?php if (OEGlobalsBag::getInstance()->getBoolean('ptkr_show_encounter')) { ?>
                            <td class="detail text-center" name="kiosk_hide">
                                <?php
                                if ($appt_enc != 0) {
                                    echo text($appt_enc);
                                    if (is_numeric($appt_enc) && isset($lockedEncounters[(int)$appt_enc])) {
                                        echo "<span class='text-success ml-1' title='" . xla('Signed') . "'>"
                                            . "<i class='fa fa-lock' aria-hidden='true'></i>"
                                            . "</span>";
                                    }
                                }
                                ?>
                            </td>
                        <?php } ?>
                        <td class="detail text-center">
                            <?php
                            if ($newarrive) {
                                echo text(oeFormatTime($newarrive));
                            }
                            ?>
                        </td>

                        <?php
                        //time in current status
                        $to_time = strtotime(date("Y-m-d H:i:s"));
                        $yestime = '0';
                        if (strtotime((string) $newend) != '') {
                            $from_time = strtotime((string) $newarrive);
                            $to_time = strtotime((string) $newend);
                            $yestime = '0';
                        } else {
                            $from_time = (($appointment['start_datetime'] ?? null) ? strtotime($appointment['start_datetime']) : null);
                            $yestime = '1';
                        }

                        $timecheck = round(abs($to_time - ($from_time ?? null)) / 60, 0);
                        if ($timecheck >= $statalert && ($statalert > '0')) { // Determine if the time in status limit has been reached.
                            echo "<td class='text-center  js-blink-infinite small' nowrap>  "; // and if so blink
                        } else {
                            echo "<td class='detail text-center' nowrap> "; // and if not do not blink
                        }
                        if (($yestime == '1') && ($timecheck >= 1) && (strtotime((string) $newarrive) != '')) {
                            echo text($timecheck . ' ' . ($timecheck >= 2 ? xl('minutes') : xl('minute')));
                        } elseif (($icon_here ?? null) || ($icon2_here ?? null)) {
                            echo "<span style='font-size:0.7rem;' onclick='return calendarpopup(" . attr_js($appt_eid) . "," . attr_js($date_squash) . ")'>" . implode('', $icon_here) . $icon2_here . "</span> " . $icon_4_CALL;
                        } elseif ($logged_in ?? null) {
                            $pat = $MedEx->display->possibleModalities($appointment);
                            echo "<span style='font-size:0.7rem;' onclick='return calendarpopup(" . attr_js($appt_eid) . "," . attr_js($date_squash) . ")'>" . $pat['SMS'] . $pat['AVM'] . $pat['EMAIL'] . "</span>";
                        }
                        //end time in current status
                        echo "</td>";
                        ?>
                        <td class="detail text-center">
                            <?php
                            if (strtotime((string) $newend) != '') {
                                echo text(oeFormatTime(substr((string) $newend, 11))) ;
                            }
                            ?>
                        </td>
                        <td class="detail text-center">
                            <?php
                            // total time in practice
                            if (strtotime((string) $newend) != '') {
                                $from_time = strtotime((string) $newarrive);
                                $to_time = strtotime((string) $newend);
                            } else {
                                $from_time = strtotime((string) $newarrive);
                                $to_time = strtotime(date("Y-m-d H:i:s"));
                            }
                            $timecheck2 = round(abs($to_time - $from_time) / 60, 0);
                            if (strtotime((string) $newarrive) != '' && ($timecheck2 >= 1)) {
                                echo text($timecheck2 . ' ' . ($timecheck2 >= 2 ? xl('minutes') : xl('minute')));
                            }
                            // end total time in practice
                            echo text($appointment['pc_time'] ?? ''); ?>
                        </td>
                        <?php
                        if (OEGlobalsBag::getInstance()->getBoolean('ptkr_show_staff')) {
                            ?>
                                <td class="detail text-left" name="kiosk_hide">
                                    <?php $userVal = $appointment['user'] ?? '';
                                    echo text(is_string($userVal) ? $userVal : '') ?>
                                </td>
                            <?php
                        }
                        if (OEGlobalsBag::getInstance()->getBoolean('drug_screen')) {
                            if (strtotime((string) $newarrive) != '') { ?>
                                <td class="detail text-center" name="kiosk_hide">
                                    <?php
                                    if ($appointment['random_drug_test'] == '1') {
                                        echo xlt('Yes');
                                    } else {
                                        echo xlt('No');
                                    } ?>
                                </td>
                                <?php
                            } else { ?>
                                <td class="detail text-center" name="kiosk_hide"></td>
                            <?php }
                            if (strtotime((string) $newarrive) != '' && $appointment['random_drug_test'] == '1') { ?>
                                <td class="detail text-center" name="kiosk_hide">
                                    <?php
                                    if (strtotime((string) $newend) != '') {
                                        // the following block allows the check box for drug screens to be disabled once the status is check out ?>
                                        <input type='checkbox' disabled='disable' class="drug_screen_completed" id="<?php echo attr($appointment['pt_tracker_id']) ?>" <?php echo ($appointment['drug_screen_completed'] == "1") ? "checked" : ""; ?> />
                                        <?php
                                    } else {
                                        ?>
                                        <input type='checkbox' class="drug_screen_completed" id='<?php echo attr($appointment['pt_tracker_id']) ?>' name="drug_screen_completed" <?php echo ($appointment['drug_screen_completed'] == "1") ? "checked" : ""; ?> />
                                        <?php
                                    } ?>
                                </td>
                                <?php
                            } else { ?>
                                <td class="detail text-center" name="kiosk_hide"></td>
                            <?php }
                        }
                        ?>
                        </tr>
                        <?php
                    } //end foreach
                    ?>
                    </tbody>
                </table>
                </div>

    <?php
}
if (!($_REQUEST['flb_table'] ?? null)) { ?>
                </div>
            </div>
        </div>
    </div><?php //end container ?>
    <!-- form used to open a new top level window when a patient row is clicked -->
    <form name='fnew' method='post' target='_blank' action='../main/main_screen.php?auth=login&site=<?php echo attr_url($session->get('site_id')); ?>'>
        <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
        <input type='hidden' name='patientID' value='0' />
        <input type='hidden' name='encounterID' value='0' />
    </form>

    <?php myLocalJS($session); ?>
    <?php echo ServiceContainer::getTwig()->render('patient_tracker/flow_board_script.html.twig', ['statuses' => ($flowBoardStore = new LegacyFlowBoardStore())->activeOptions(FlowBoardChange::STATUS_LIST), 'rooms' => $flowBoardStore->activeOptions(FlowBoardChange::ROOM_LIST), 'dateFormat' => OEGlobalsBag::getInstance()->getInt('date_display_format'), 'today' => date('Y-m-d'), 'firstDayOfWeek' => OEGlobalsBag::getInstance()->getInt('first_day_week')]); ?>
</body>
</html>
    <?php
} //end of second !$_REQUEST['flb_table']


exit;
// TODO @zmilan: Check why we do not totally remove this code under
function myLocalJS(SessionInterface $session): void
{
    ?>
    <script>
        var auto_refresh = null;
        //this can be refined to redact HIPAA material using @media print options.
        window.parent.$("[name='flb']").attr('allowFullscreen', 'true');
        $("[name='kiosk_hide']").show();
        $("[name='kiosk_show']").hide();

        function print_FLB() {
            window.print();
        }

        function toggleSelectors() {
            top.restoreSession();
            if ($("#flb_selectors").css('display') === 'none') {
                $.post("<?php echo OEGlobalsBag::getInstance()->getWebRoot() . "/interface/patient_tracker/patient_tracker.php"; ?>", {
                    setting_selectors: 'block',
                    csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken($session)); ?>
                }).done(
                    function (data) {
                        $("#flb_selectors").slideToggle();
                        if($("#flb_caret").hasClass('text-danger')) {
                          $("#flb_caret").removeClass('text-danger');
                        }
                        $("#flb_caret").addClass('text-body');
                });
            } else {
                $.post("<?php echo OEGlobalsBag::getInstance()->getWebRoot() . "/interface/patient_tracker/patient_tracker.php"; ?>", {
                    setting_selectors: 'none',
                    csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken($session)); ?>
                }).done(
                    function (data) {
                        $("#flb_selectors").slideToggle();
                        if($("#flb_caret").hasClass('text-body')) {
                          $("#flb_caret").removeClass('text-body');
                        }
                        $("#flb_caret").addClass('text-danger');
                });
            }
            $("#print_caret").toggleClass('fa-caret-up').toggleClass('fa-caret-down');
        }

        /**
         * This function refreshes the whole flb_table according to our to/from dates.
         * inPlace: a change by the user; the table stays, dimmed, until the new one replaces it.
         * Only the newest refresh draws, so a slow earlier one can't replace it.
         */
        var refreshGeneration = 0;
        function refreshMe(fromTimer, inPlace) {
            var generation = ++refreshGeneration;

            if (inPlace) {
                $("#flb_table").addClass('flb-loading');
                skip_timeout_reset = 0;
            } else if (typeof fromTimer === 'undefined' || !fromTimer) {
                //Show loader in the first loading or manual loading not by timer
                $("#flb_table").html('');
                $('#loader').show();
                skip_timeout_reset = 0;
            } else {
                skip_timeout_reset = 1;
            }

            var startRequestTime = Date.now();
            top.restoreSession();
            var posting = $.post('../patient_tracker/patient_tracker.php', {
                flb_table: '1',
                form_from_date: $("#form_from_date").val(),
                form_to_date: $("#form_to_date").val(),
                form_facility: $("#form_facility").val(),
                form_provider: $("#form_provider").val(),
                form_apptstatus: $("#form_apptstatus").val(),
                // The patient boxes filter only in the browser (refineMe()): the server matches
                // names and IDs differently, so rows it left out could not come back.
                form_apptcat: $("#form_apptcat").val(),
                kiosk: $("#kiosk").val(),
                skip_timeout_reset: skip_timeout_reset,
                csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken($session)); ?>
            }).done(
                function (data) {
                    if (generation !== refreshGeneration) {
                        return;
                    }
                    //minimum 400 ms of loader (In the first loading or manual loading not by timer)
                    if(!inPlace && (typeof fromTimer === 'undefined' || !fromTimer) && Date.now() - startRequestTime < 400 ){
                        setTimeout(function () {
                            if (generation === refreshGeneration) {
                                drawTable(data);
                            }
                        }, 500);
                    } else {
                        drawTable(data)
                    }
                }).fail(function () {
                    if (generation === refreshGeneration) {
                        $('#loader').hide();
                        $("#flb_table").removeClass('flb-loading');
                        window.flowBoardLoadFailed?.();
                    }
                });
            return posting;
        }

        function drawTable(data) {

            $('#loader').hide();
            $("#flb_table").html(data).removeClass('flb-loading');
            if ($("#kiosk").val() === '') {
            $("[name='kiosk_hide']").show();
            $("[name='kiosk_show']").hide();
            } else {
            $("[name='kiosk_hide']").hide();
            $("[name='kiosk_show']").show();
            }

            refineMe();

            initTableButtons();

        }

        function refreshme() {
            // Just need this to support refreshme call from the popup used for recurrent appt
            refreshMe();
        }

        /**
         * This function hides all then shows only the flb_table rows that match our selection, client side.
         * It is called on initial load, on refresh and 'onchange/onkeyup' of a flow board parameter.
         */
        function refineMe() {
            var apptcatV = $("#form_apptcat").val();
            var apptstatV = $("#form_apptstatus").val();
            var facV = $("#form_facility").val();
            var provV = $("#form_provider").val();
            var pidV = String($("#form_patient_id").val());
            var pidRE = new RegExp(pidV, 'g');
            var pnameV = $("#form_patient_name").val();
            var pnameRE = new RegExp(pnameV, 'ig');

            //and hide what we don't want to show
            $('#flb_table tbody tr').hide().filter(function () {
                var d = $(this).data();
                meets_cat = (apptcatV === '') || (apptcatV == d.apptcat);
                meets_stat = (apptstatV === '') || (apptstatV == d.apptstatus);
                meets_fac = (facV === '') || (facV == d.facility);
                meets_prov = (provV === '') || (provV == d.provider);
                meets_pid = (pidV === '');
                if ((pidV > '') && pidRE.test(d.pid)) {
                    meets_pid = true;
                }
                meets_pname = (pnameV === '');
                if ((pnameV > '') && pnameRE.test(d.pname)) {
                    meets_pname = true;
                }
                return meets_pname && meets_pid && meets_cat && meets_stat && meets_fac && meets_prov;
            }).show();
            window.flowBoardRedrawn?.(document.getElementById('flb_table'));
        }

        // popup for calendar add edit
        function calendarpopup(eid, date_squash) {
            top.restoreSession();
            dlgopen('../main/calendar/add_edit_event.php?eid=' + encodeURIComponent(eid) + '&date=' + encodeURIComponent(date_squash), '_blank', 775, 500);
            return false;
        }

        // used to display the patient demographic and encounter screens
        function topatient(newpid, enc) {
            if ($('#setting_new_window').val() === 'checked') {
                openNewTopWindow(newpid, enc);
            }
            else {
                top.restoreSession();
                const params = new URLSearchParams({set_pid: newpid});
                if (enc > 0) {
                    params.set('set_encounterid', enc);
                }
                params.set('csrf_token_form', top.csrf_token_js);
                top.RTop.location = <?php echo js_escape(OEGlobalsBag::getInstance()->getWebRoot() . '/interface/patient_file/summary/demographics.php?'); ?> + params;
            }
        }

        // opens the demographic and encounter screens in a new window
        function openNewTopWindow(newpid, newencounterid) {
            document.fnew.patientID.value = newpid;
            document.fnew.encounterID.value = newencounterid;
            top.restoreSession();
            document.fnew.submit();
        }

        //opens the two-way SMS phone app
        /**
         * @return {boolean}
         */
        // AI-generated code start (GitHub Copilot) - Refactored to use URLSearchParams
        function SMS_bot(pid) {
            top.restoreSession();
            var from = <?php echo js_escape($from_date ?? ''); ?>;
            var to = <?php echo js_escape($to_date ?? ''); ?>;
            var oefrom = <?php echo js_escape(oeFormatShortDate($from_date ?? null)); ?>;
            var oeto = <?php echo js_escape(oeFormatShortDate($to_date ?? null)); ?>;
            const params = new URLSearchParams({
                nomenu: '1',
                go: 'SMS_bot',
                pid: pid,
                to: to,
                from: from,
                oeto: oeto,
                oefrom: oefrom
            });
            window.open('../main/messages/messages.php?' + params.toString(), 'SMS_bot', 'width=370,height=600,resizable=0');
            return false;
        }
        // AI-generated code end

        function kiosk_FLB() {
            $("#kiosk").val('1');
            $("[name='kiosk_hide']").hide();
            $("[name='kiosk_show']").show();

            var i = document.getElementById("flb_table");
            // go full-screen
            if (i.requestFullscreen) {
                i.requestFullscreen();
            } else if (i.webkitRequestFullscreen) {
                i.webkitRequestFullscreen();
            } else if (i.mozRequestFullScreen) {
                i.mozRequestFullScreen();
            } else if (i.msRequestFullscreen) {
                i.msRequestFullscreen();
            }
            // refreshMe();
        }

        function KioskUp() {
            var kv = $("#kiosk").val();
            if (kv == '0') {
                $("#kiosk").val('1');
                $("[name='kiosk_hide']").show();
                $("[name='kiosk_show']").hide();
            } else {
                $("#kiosk").val('0');
                $("[name='kiosk_hide']").hide();
                $("[name='kiosk_show']").show();
            }
        }

        $(function () {
            refreshMe();
            $("#kiosk").val('');
            $("[name='kiosk_hide']").show();
            $("[name='kiosk_show']").hide();

            onresize = function () {
                var state = 1 >= outerHeight - innerHeight ? "fullscreen" : "windowed";
                if (window.state === state) return;
                window.state = state;
                var event = document.createEvent("Event");
                event.initEvent(state, true, true);
                window.dispatchEvent(event);
            };

            ["fullscreenchange", "webkitfullscreenchange", "mozfullscreenchange", "msfullscreenchange"].forEach(
                eventType => document.addEventListener(eventType, KioskUp, false)
            );

            <?php if (OEGlobalsBag::getInstance()->get('pat_trkr_timer') != '0') { ?>
                var reftime = <?php echo js_escape(OEGlobalsBag::getInstance()->get('pat_trkr_timer')); ?>;
                var parsetime = reftime.split(":");
                parsetime = (parsetime[0] * 60) + (parsetime[1] * 1) * 1000;
                if (auto_refresh) clearInteral(auto_refresh);
                auto_refresh = setInterval(function () {
                    refreshMe(true) // this will run after every parsetime seconds
                }, parsetime);
            <?php } ?>

            $('.js-blink-infinite').each(function () {
                // set up blinking text
                var elem = $(this);
                setInterval(function () {
                    if (elem.css('visibility') === 'hidden') {
                        elem.css('visibility', 'visible');
                    } else {
                        elem.css('visibility', 'hidden');
                    }
                }, 500);
            });
            // toggle of the check box status for drug screen completed and ajax call to update the database
            $('body').on('click', '.drug_screen_completed', function () {
                top.restoreSession();
                if (this.checked) {
                    testcomplete_toggle = "true";
                } else {
                    testcomplete_toggle = "false";
                }
                $.post("../../library/ajax/drug_screen_completed.php", {
                    trackerid: this.id,
                    testcomplete: testcomplete_toggle,
                    csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken($session)); ?>
                });
            });

            // mdsupport - Immediately post changes to setting_new_window
            $('body').on('click', '#setting_new_window', function () {
                $('#setting_new_window').val(this.checked ? 'checked' : ' ');
                top.restoreSession();
                $.post("<?php echo OEGlobalsBag::getInstance()->getWebRoot() . "/interface/patient_tracker/patient_tracker.php"; ?>", {
                    setting_new_window: $('#setting_new_window').val(),
                    csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken($session)); ?>
                }).done(
                    function (data) {
                });
            });

            $('[data-toggle="tooltip"]').tooltip();

            $('.datepicker').datetimepicker({
                <?php $datetimepicker_timepicker = false; ?>
                <?php $datetimepicker_showseconds = false; ?>
                <?php $datetimepicker_formatInput = true; ?>
                <?php require(OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'); ?>
                <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
            });

        });

        function initTableButtons() {
            $('#refreshme').click(function () {
                refreshMe();
                refineMe();
            });
        }

        initTableButtons();

    </script>
<?php }
?>
