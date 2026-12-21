<?php

/**
 * Add or edit an event in the calendar.
 *
 * The event editor looks something like this:
 *
 * //------------------------------------------------------------//
 * // Category __________________V   O All day event             //
 * // Date     _____________ [?]     O Time     ___:___ __V      //
 * // Title    ___________________     duration ____ minutes     //
 * // Patient  _(Click_to_select)_                               //
 * // Provider __________________V   X Repeats  ______V ______V  //
 * // Status   __________________V     until    __________ [?]   //
 * // Comments ________________________________________________  //
 * //                                                            //
 * //       [Save]  [Find Available]  [Delete]  [Cancel]         //
 * //------------------------------------------------------------//
 *
 * @package   OpenEMR
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @copyright Copyright (c) 2005-2013 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2017 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2021 Sherwin Gaddis <sherwingaddis@gmail.com>
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . '/../../globals.php');
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . '/options.inc.php');
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . '/encounter_events.inc.php');
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . '/patient_tracker.inc.php');
require_once(\OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir() . '/group.inc.php');

use OpenEMR\Appointment\AppointmentProviders;
use OpenEMR\Appointment\AppointmentSharing;
use OpenEMR\Appointment\FollowupInterval;
use OpenEMR\Appointment\VisitList\VisitListEditor;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\BC\Utilities;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Calendar\DayOfWeek;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Appointments\AppointmentDialogCloseEvent;
use OpenEMR\Events\Appointments\AppointmentRenderEvent;
use OpenEMR\Events\Appointments\AppointmentSetEvent;
use OpenEMR\Services\HolidayService;
use Symfony\Component\HttpFoundation\Response;

 // Check access control
if (!AclMain::aclCheckCore('patients', 'appt', '', ['write','wsome'])) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/appt: Edit/Add Event", xl("Edit/Add Event"));
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();

/* Things that might be passed by our opener. */
$eid           = filter_input(INPUT_GET, 'eid', FILTER_VALIDATE_INT) ?: 0; // only for existing events
$date          = $_GET['date'] ?? null;        // this and below only for new events
$userid        = filter_input(INPUT_GET, 'userid', FILTER_VALIDATE_INT) ?: 0;
$default_catid = !empty($_GET['catid']) ? $_GET['catid'] : (!empty(OEGlobalsBag::getInstance()->getString('default_visit_category') ?? '') ? OEGlobalsBag::getInstance()->getString('default_visit_category') : '5');

// form logic fails if not set to boolean
if (isset($_GET['group'])) {
    $_GET['group'] = $_GET['group'] == "true";
}
if (isset($_GET['prov'])) {
    // The calendar passes the category type (1). The provider tab link passes the word true.
    $provFlag = $_GET['prov'];
    $_GET['prov'] = in_array($provFlag, [true, 'true', '1', 1], true);
}
$_POST['form_date'] = DateToYYYYMMDD($_POST['form_date'] ?? null);
$_POST['form_enddate'] = DateToYYYYMMDD($_POST['form_enddate'] ?? null) ?: null;

$date = $date ? substr((string) $date, 0, 4) . '-' . substr((string) $date, 4, 2) . '-' . substr((string) $date, 6) : date("Y-m-d");

$starttimem = '00';
if (isset($_GET['starttimem'])) {
    $starttimem = substr('00' . $_GET['starttimem'], -2);
}

if (isset($_GET['starttimeh'])) {
    $starttimeh = $_GET['starttimeh'];
    if (OEGlobalsBag::getInstance()->get('time_display_format')  == 1 && isset($_GET['startampm'])) {
        if ($_GET['startampm'] == '2' && $starttimeh < 12) {
            $starttimeh += 12;
        }
    }
} else {
    $starttimeh = date("G");
}
/* some defaults to start */
$startampm = '';
$info_msg = "";
$duration = 0;
$endtime = '';
$starttime = '';
$event_date = '';
$locationspec = '';
$multiple_value = 0;
$my_recurrtype = 0;
$noRecurrspec = [];
$providers_current = [];
$recurrence_end_date = '';
$recurrspec = [];
$e2f = '';
$new_eid = 0;
$g_edit = AclMain::aclCheckCore("groups", "gcalendar", false, 'write');
$g_view = AclMain::aclCheckCore("groups", "gcalendar", false, 'view');


$eventDispatcher = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();

?>
<!DOCTYPE html>
<html>
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
<?php Header::setupHeader(['common', 'datetime-picker', 'opener']); ?>
<title><?php echo $eid ? xlt('Edit') : xlt('Add New{{Event}}') ?> <?php echo xlt('Event');?></title>

<!-- validation library -->
<!--//Not lbf forms use the new validation, please make sure you have the corresponding values in the list Page validation-->
<?php
$use_validate_js = 1;
require_once(OEGlobalsBag::getInstance()->getSrcDir() . "/validation/validation_script.js.php");
// Gets validation rules from Page Validation list.
// Note that for technical reasons, we are bypassing the standard validateUsingPageRules() call.
$have_group_global_enabled = true;
if ((!$g_edit && !$g_view) || (!OEGlobalsBag::getInstance()->getBoolean('enable_group_therapy'))) {
    $_GET['group'] = false;
    $have_group_global_enabled = false;
}

if ($_GET['group'] == true) {
    // groups tab
    $collectthis = collectValidationPageRules("/interface/main/calendar/add_edit_event.php?group=true");
} elseif (!empty($_GET['prov'])) {
    // providers tab
    $collectthis = collectValidationPageRules("/interface/main/calendar/add_edit_event.php?prov=true");
} else { // patient tab
    $collectthis = collectValidationPageRules("/interface/main/calendar/add_edit_event.php");
}

$collectthis = empty($collectthis) ? "undefined" : json_sanitize($collectthis[array_keys($collectthis)[0]]["rules"]);

$group_disabled = ($_GET['group'] && !$g_edit && $have_group_global_enabled ) ? ' disabled=true; ' : '';
if ($group_disabled) {
    echo '<script>$(function () {$("input").prop("disabled", true);$("select").prop("disabled", true);}) </script>';
}

function InsertEventFull()
{
    global $new_multiple_value,$provider,$event_date,$duration,$recurrspec,$starttime,$endtime,$locationspec;
    // Set after the posted keys, so none of them can stand in for it; a Duplicate without the field keeps its source's.
    // A duplicate is inserted shared as its source, for the same people, so it keeps the
    // source's follow-up; its sharing, its follow-up and whether the user may set one all
    // come from one read of it. A new appointment (no source) is public and the user's.
    $source = CurrentRequest::get()->query->getInt('eid');
    $sourceRow = $source > 0 ? FollowupInterval::stored($source) : null;
    if ($source > 0 && $sourceRow === null) {
        (new Response(ServiceContainer::getTwig()->render('calendar/add_edit_event/refused.html.twig', ['message' => xl('The appointment to duplicate no longer exists.')])))->send();
        exit();
    }
    $userId = SessionWrapperFactory::getInstance()->getActiveSession()->get('authUserID');
    $followupForm = FollowupInterval::form(CurrentRequest::get()->request, FollowupInterval::shownForRow(
        OEGlobalsBag::getInstance()->getBoolean('gbl_appt_followup_interval'),
        $sourceRow,
        is_scalar($userId) ? (string) $userId : ''
    ));
    $copy = $sourceRow === null ? ['sharing' => AppointmentSharing::PUBLIC, 'informant' => null] : AppointmentSharing::copyFrom($sourceRow);
    $followup = FollowupInterval::keptFrom($followupForm, $sourceRow, true);
    // =======================================
    // multi providers case
    // =======================================
    if (is_array($_POST['form_provider'])) {
        // obtain the next available unique key to group multiple providers around some event
        $q = sqlStatement("SELECT MAX(pc_multiple) as max FROM openemr_postcalendar_events");
        $max = sqlFetchArray($q);
        $new_multiple_value = $max['max'] + 1;

        $pc_eid = null;
        foreach ($_POST['form_provider'] as $provider) {
            $args = $_POST;
            // specify some special variables needed for the INSERT
            $args['new_multiple_value'] = $new_multiple_value;
            $args['form_provider'] = $provider;
            $args['event_date'] = $event_date;
            $args['duration'] = $duration * 60;
            $args['recurrspec'] = $recurrspec;
            $args['starttime'] = $starttime;
            $args['endtime'] = $endtime;
            $args['locationspec'] = $locationspec;
            $args['followup_interval'] = $followup;
            $args['sharing'] = $copy['sharing']; // whatever was posted
            $pc_eid_temp = InsertEvent($args, 'general', $copy['informant']);
            if ($pc_eid == null) {
                $pc_eid = $pc_eid_temp;
            }
        }

        return $pc_eid;


        // ====================================
        // single provider
        // ====================================
    }

    $args = $_POST;
    // specify some special variables needed for the INSERT
    $args['new_multiple_value'] = "";
    $args['event_date'] = $event_date;
    $args['duration'] = $duration * 60;
    $args['recurrspec'] = $recurrspec;
    $args['starttime'] = $starttime;
    $args['endtime'] = $endtime;
    $args['locationspec'] = $locationspec;
    $args['followup_interval'] = $followup;
    $args['sharing'] = $copy['sharing']; // whatever was posted
    return InsertEvent($args, 'general', $copy['informant']);
}

function DOBandEncounter($pc_eid): void
{
     global $event_date,$info_msg;
     // Save new DOB if it's there.
     $patient_dob = trim($_POST['form_dob'] ?? '');
     $tmph = (int)$_POST['form_hour'];
     $tmpm = (int)$_POST['form_minute'];
    if (!empty($_POST['form_ampm']) && ($_POST['form_ampm'] == '2' && $tmph < 12)) {
        $tmph += 12;
    }

     $appttime = "$tmph:$tmpm:00";

    if ($patient_dob && $_POST['form_pid']) {
        QueryUtils::sqlStatementThrowException("UPDATE patient_data SET DOB = ? WHERE pid = ?", [$patient_dob, $_POST['form_pid']]);
    }

    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    // Manage tracker status.
    // And auto-create a new encounter if appropriate.
    if (!empty($_POST['form_pid'])) {
        $is_tracker = is_tracker_encounter_exist($event_date, $appttime, $_POST['form_pid'], $_GET['eid']);
        $is_checkin = is_checkin($_POST['form_apptstatus']);
        if (
            (int)OEGlobalsBag::getInstance()->get('auto_create_new_encounters')
            && $event_date == date('Y-m-d')
            && $is_checkin == '1'
            && !$is_tracker
        ) {
            $encounter = todaysEncounterCheck($_POST['form_pid'], $event_date, $_POST['form_comments'], $_POST['facility'], $_POST['billing_facility'], $_POST['form_provider'], $_POST['form_category'], false);
            if ($encounter) {
                $info_msg .= xl("New encounter created with id");
                $info_msg .= " $encounter";
            }

            # Capture the appt status and room number for patient tracker. This will map the encounter to it also.
            if (OEGlobalsBag::getInstance()->has('temporary-eid-for-manage-tracker') || !empty($_GET['eid'])) {
                // Note that the temporary-eid-for-manage-tracker is used to capture the eid for new appointments and when separate a recurring
                // appointment. It is set in the InsertEvent() function. Note that in the case of separating a recurrent appointment, the get eid
                // parameter is actually erroneous(is eid of the recurrent appt and not the new separated appt), so need to use the
                // temporary-eid-for-manage-tracker global instead.
                $temp_eid = OEGlobalsBag::getInstance()->get('temporary-eid-for-manage-tracker') ?? $_GET['eid'];
                manage_tracker_status($event_date, $appttime, $temp_eid, $_POST['form_pid'], $session->get('authUser'), $_POST['form_apptstatus'], $_POST['form_room'], $encounter);
            }
        } else {
            # Capture the appt status and room number for patient tracker.
            if (!empty($_GET['eid'])) {
                manage_tracker_status($event_date, $appttime, $_GET['eid'], $_POST['form_pid'], $session->get('authUser'), $_POST['form_apptstatus'], $_POST['form_room'], $is_tracker);
            }
        }
    }

    // auto create encounter for therapy group
    if (!empty($_POST['form_gid'])) {
        // status Took Place is the check in of therapy group
        if (OEGlobalsBag::getInstance()->get('auto_create_new_encounters') && $event_date == date('Y-m-d') && $_POST['form_apptstatus'] == '=') {
            $encounter = todaysTherapyGroupEncounterCheck($_POST['form_gid'], $event_date, $_POST['form_comments'], $_POST['facility'], $_POST['billing_facility'], $_POST['form_provider'], $_POST['form_category'], false, $pc_eid);
            if ($encounter) {
                $info_msg .= xl("New group encounter created with id");
                $info_msg .= " $encounter";
            }
        }
    }
}


 /*This function is used for setting the date of the first event when using the "day_every_week" repetition mechanism.
 When the 'start date' is not one of the days chosen for the repetition, the start date needs to be changed to the first
 occurrence of one of these set days. */
function setEventDate($start_date, $recurrence)
{
    $timestamp = strtotime((string) $start_date);
    $day = date('w', $timestamp);
    // If the 'start date' is one of the set days
    if (in_array(($day + 1), explode(',', (string) $recurrence))) {
        return $start_date;
    }

    // else: (we need to change start date to first occurrence of one of the set days)

    $new_date = getTheNextAppointment($start_date, $recurrence);

    return $new_date;
}

// A follow-up longer than the field allows is refused before anything is saved
// (the facility fix-up below included), not cut.
// While Show Appointment Follow-up is off, or for an appointment the user can't see the details of,
// the form has no follow-up, so saves keep the stored one.
// Whether this appointment shows the follow-up field, and so takes a posted one (FollowupInterval::shownFor()).
$followupShown = FollowupInterval::shownFor(
    OEGlobalsBag::getInstance()->getBoolean('gbl_appt_followup_interval'),
    CurrentRequest::get()->query->getInt('eid'),
    is_scalar($session->get('authUserID')) ? (string) $session->get('authUserID') : ''
);
$followupForm = FollowupInterval::form(CurrentRequest::get()->request, $followupShown);
if (in_array(CurrentRequest::get()->request->getString('form_action'), ['save', 'duplicate'], true) && FollowupInterval::isTooLong($followupForm)) {
    (new Response(ServiceContainer::getTwig()->render('calendar/add_edit_event/refused.html.twig', ['message' => xl('The follow-up is too long.')])))->send();
    exit();
}

// EVENTS TO FACILITIES (lemonsoftware)
// (CHEMED) get facility name
// edit event case - if there is no association made, then insert one with the first facility
if ($eid) {
    $selfacil = '';
    $facility = sqlQuery("SELECT pc_facility, pc_multiple, pc_aid, facility.name
                            FROM openemr_postcalendar_events
                              LEFT JOIN facility ON (openemr_postcalendar_events.pc_facility = facility.id)
                              WHERE pc_eid = ?", [$eid]);
        // if ( !$facility['pc_facility'] ) {
    if (is_array($facility) && !$facility['pc_facility']) {
        $qmin = sqlQuery("SELECT facility_id as minId, facility FROM users WHERE id = ?", [$facility['pc_aid']]);
        $min  = $qmin['minId'];
        $min_name = $qmin['facility'];

        // multiple providers case
        if (OEGlobalsBag::getInstance()->getBoolean('select_multi_providers')) {
            $mul  = $facility['pc_multiple'];
            QueryUtils::sqlStatementThrowException("UPDATE openemr_postcalendar_events SET pc_facility = ? WHERE pc_multiple = ?", [$min, $mul]);
        }

        // EOS multiple

        QueryUtils::sqlStatementThrowException("UPDATE openemr_postcalendar_events SET pc_facility = ? WHERE pc_eid = ?", [$min, $eid]);
        $e2f = $min;
        $e2f_name = $min_name;
    } else {
          // not edit event
        if (!$facility['pc_facility'] && $session->get('pc_facility')) {
            $e2f = $session->get('pc_facility');
        } elseif (!$facility['pc_facility'] && $_COOKIE['pc_facility'] && OEGlobalsBag::getInstance()->getBoolean('set_facility_cookie')) {
                $e2f = $_COOKIE['pc_facility'];
        } else {
            $e2f = $facility['pc_facility'];
            $e2f_name = $facility['name'];
        }
    }
}

// EOS E2F
//=============================================================================================================================
if (!empty($_POST['form_action']) && ($_POST['form_action'] == "duplicate" || $_POST['form_action'] == "save")) {
    // Compute start and end time strings to be saved.
    if ($_POST['form_allday']) {
        $tmph = 0;
        $tmpm = 0;
        $duration = 24 * 60;
    } else {
        $tmph = (int) $_POST['form_hour'];
        $tmpm = (int) $_POST['form_minute'];
        if (!empty($_POST['form_ampm']) && ($_POST['form_ampm'] == '2' && $tmph < 12)) {
            $tmph += 12;
        }

        $duration = abs($_POST['form_duration']); // fixes #395
    }

        $starttime = "$tmph:$tmpm:00";
        //
        $tmpm += $duration;
    while ($tmpm >= 60) {
        $tmpm -= 60;
        ++$tmph;
    }

        $endtime = "$tmph:$tmpm:00";

        // Set up working variables related to repeated events.
        $my_recurrtype = 0;
        // Parse as int at the HTTP boundary: the builder has strict int
        // parameters, and "0 + $_POST[...]" would yield a float for crafted
        // decimal input, triggering TypeError before the builder can reject
        // it. FILTER_VALIDATE_INT returns int or false/null, and the builder
        // validates the 0 -> out-of-bounds case itself.
        $my_repeat_freq = filter_input(INPUT_POST, 'form_repeat_freq', FILTER_VALIDATE_INT) ?: 0;
        $my_repeat_type = filter_input(INPUT_POST, 'form_repeat_type', FILTER_VALIDATE_INT) ?: 0;
        $my_repeat_on_num  = 1;
        $my_repeat_on_day  = 0;
        $my_repeat_on_freq = 0;

         // the starting date of the event, pay attention with this value
         // when editing recurring events -- JRM Oct-08
         $event_date = $_POST['form_date'];

         // If used new recurrence mechanism of set days every week
    if (!empty($_POST['days_every_week'])) {
        $my_recurrtype = 3;
       // loop through checkboxes and insert encounter days into array
        $days_every_week_arr = [];
        for ($i = 1; $i <= 7; $i++) {
            if (!empty($_POST['day_' . $i])) {
                $days_every_week_arr[] = $i;
            }
        }

        $my_repeat_freq = implode(",", $days_every_week_arr);
        $my_repeat_type = 6; // Keep this as 6. It signifies days of the week recurrence.
        $event_date = setEventDate($_POST['form_date'], $my_repeat_freq);
    } elseif (!empty($_POST['form_repeat'])) {
        $spec = \OpenEMR\Common\Calendar\RecurrenceSpecBuilder::fromRepeatForm(
            (string) $event_date,
            $my_repeat_type,
            $my_repeat_freq,
        );
        $my_recurrtype     = $spec->recurrType;
        $my_repeat_type    = $spec->repeatType;
        $my_repeat_freq    = $spec->repeatFreq;
        $my_repeat_on_day  = $spec->repeatOnDay;
        $my_repeat_on_num  = $spec->repeatOnNum;
        $my_repeat_on_freq = $spec->repeatOnFreq;
    }


        // Useless garbage that we must save.
        $locationspecs = [
            "event_location" => "",
            "event_street1" => "",
            "event_street2" => "",
            "event_city" => "",
            "event_state" => "",
            "event_postal" => ""
                    ];
        $locationspec = serialize($locationspecs);

        // capture the recurring specifications
        $recurrspec = [
            "event_repeat_freq" => "$my_repeat_freq",
            "event_repeat_freq_type" => "$my_repeat_type",
            "event_repeat_on_num" => "$my_repeat_on_num",
            "event_repeat_on_day" => "$my_repeat_on_day",
            "event_repeat_on_freq" => "$my_repeat_on_freq",
            "exdate" => $_POST['form_repeat_exdate']
        ];

        //
        if ($my_recurrtype === 2) { // Added by epsdky 2016 (details in commit)
            if ($_POST['old_repeats'] == 2) {
                if ($_POST['rt2_flag2']) {
                    $recurrspec['rt2_pf_flag'] = "1";
                }
            } else {
                $recurrspec['rt2_pf_flag'] = "1";
            }
        } // End of addition by epsdky
        //
        // no recurr specs, this is used for adding a new non-recurring event
        $noRecurrspec = [
            "event_repeat_freq" => "",
            "event_repeat_freq_type" => "",
            "event_repeat_on_num" => "1",
            "event_repeat_on_day" => "0",
            "event_repeat_on_freq" => "0",
            "exdate" => ""
        ];
}

if (!empty($_POST['form_action']) && ($_POST['form_action'] == "duplicate")) {
    $eid = InsertEventFull();
    DOBandEncounter($eid);
}

$visitListEditor = new VisitListEditor(calendarInterval: max(1, OEGlobalsBag::getInstance()->getInt('calendar_interval', 15)));
$visitListBefore = $visitListEditor->beforeSave(CurrentRequest::get()->request, VisitListEditor::eventId($eid));

// If we are saving, then save and close the window.
//
if (!empty($_POST['form_action']) && ($_POST['form_action'] == "save")) {
    /* =======================================================
     *                    UPDATE EVENTS
     * =====================================================*/
    if ($eid) {
        // what is multiple key around this $eid?
        // and pc_sharing: the rows that replace part of it (Current, Future, an added provider) keep it
        $row = sqlQuery("SELECT pc_multiple, pc_sharing, pc_informant FROM openemr_postcalendar_events WHERE pc_eid = ?", [$eid]);
        // and its author when private or busy-only, who alone sees its details: a save by someone
        // else doesn't hand those (the follow-up included) to them, as a hover move doesn't
        $keptAuthor = is_array($row) ? AppointmentSharing::copyFrom($row)['informant'] : null;

        // ====================================
        // multiple providers
        // ====================================
        if (OEGlobalsBag::getInstance()->getBoolean('select_multi_providers') && $row['pc_multiple']) {
            // obtain current list of providers regarding the multiple key
            $up = sqlStatement("SELECT pc_aid FROM openemr_postcalendar_events WHERE pc_multiple=?", [$row['pc_multiple']]);
            while ($current = sqlFetchArray($up)) {
                $providers_current[] = $current['pc_aid'];
            }

            // get the new list of providers from the submitted form
            $providers_new = $_POST['form_provider'];
            // read before the series rows change; the Provider tab has no interval field
            $keptFollowup = FollowupInterval::kept($followupForm, CurrentRequest::get()->query->getInt('eid'), true);

            // ===== Only current event of repeating series =====
            if ($_POST['recurr_affect'] == 'current') {
                // update all existing event records to exclude the current date
                foreach ($providers_current as $provider) {
                    // update the provider's original event
                    // get the original event's repeat specs
                    $origEvent = sqlQuery("SELECT pc_recurrspec FROM openemr_postcalendar_events " .
                    " WHERE pc_aid = ? AND pc_multiple=?", [$provider,$row['pc_multiple']]);
                    $oldRecurrspec = unserialize($origEvent['pc_recurrspec'], ['allowed_classes' => false]);
                    $selected_date = date("Ymd", strtotime((string) $_POST['selected_date']));
                    if ($oldRecurrspec['exdate'] != "") {
                        $oldRecurrspec['exdate'] .= "," . $selected_date;
                    } else {
                        $oldRecurrspec['exdate'] .= $selected_date;
                    }

                    // mod original event recur specs to exclude this date
                        QueryUtils::sqlStatementThrowException(
                            "UPDATE openemr_postcalendar_events SET pc_recurrspec = ? WHERE pc_aid = ? AND pc_multiple = ?",
                            [serialize($oldRecurrspec), $provider, $row['pc_multiple']]
                        );
                }

                // obtain the next available unique key to group multiple providers around some event
                $q = sqlStatement("SELECT MAX(pc_multiple) as max FROM openemr_postcalendar_events");
                $max = sqlFetchArray($q);
                $new_multiple_value = $max['max'] + 1;

                // insert a new event record for each provider selected on the form
                foreach ($providers_new as $provider) {
                    // insert a new event on this date with POST form data
                    $args = $_POST;
                    // specify some special variables needed for the INSERT
                    $args['new_multiple_value'] = $new_multiple_value;
                    $args['form_provider'] = $provider;
                    $args['event_date'] = $event_date;
                    $args['duration'] = $duration * 60;
                    // this event is forced to NOT REPEAT
                    $args['form_repeat'] = "0";
                    $args['days_every_week'] = "0";
                    $args['recurrspec'] = $noRecurrspec;
                    $args['form_enddate'] = null;
                    $args['starttime'] = $starttime;
                    $args['endtime'] = $endtime;
                    $args['locationspec'] = $locationspec;
                    $args['followup_interval'] = $keptFollowup;
                    $args['sharing'] = $row['pc_sharing'];
                    InsertEvent($args, 'general', $keptAuthor);
                }
            } elseif ($_POST['recurr_affect'] == 'future') { // ===== Future Recurring events of a repeating series =====
                // update all existing event records to
                // stop recurring on this date-1
                $selected_date = date("Y-m-d", (strtotime((string) $_POST['selected_date']) - 24 * 60 * 60));
                foreach ($providers_current as $provider) {
                    // In case of a change in the middle of the event
                    if (strcmp((string) $_POST['event_start_date'], (string) $_POST['selected_date']) !== 0) {
                        // mod original event recur specs to end on this date
                        QueryUtils::sqlStatementThrowException(
                            "UPDATE openemr_postcalendar_events SET pc_enddate = ? WHERE pc_aid = ? AND pc_multiple = ?",
                            [$selected_date, $provider, $row['pc_multiple']]
                        );
                    } else { // In case of a change in the event head
                        QueryUtils::sqlStatementThrowException(
                            "DELETE FROM openemr_postcalendar_events WHERE pc_aid = ? AND pc_multiple = ?",
                            [$provider, $row['pc_multiple']]
                        );
                    }
                }

                // obtain the next available unique key to group multiple providers around some event
                $q = sqlStatement("SELECT MAX(pc_multiple) as max FROM openemr_postcalendar_events");
                $max = sqlFetchArray($q);
                $new_multiple_value = $max['max'] + 1;

                // insert a new event record for each provider selected on the form
                foreach ($providers_new as $provider) {
                    // insert a new event on this date with POST form data
                    $args = $_POST;
                    // specify some special variables needed for the INSERT
                    $args['new_multiple_value'] = $new_multiple_value;
                    $args['form_provider'] = $provider;
                    $args['event_date'] = $event_date;
                    $args['duration'] = $duration * 60;
                    $args['recurrspec'] = $recurrspec;
                    $args['starttime'] = $starttime;
                    $args['endtime'] = $endtime;
                    $args['locationspec'] = $locationspec;
                    $args['followup_interval'] = $keptFollowup;
                    $args['sharing'] = $row['pc_sharing'];
                    InsertEvent($args, 'general', $keptAuthor);
                }
            } else {
                /* =================================================================== */
                // ===== a Single event or All events in a repeating series ==========
                /* =================================================================== */

                // this difference means that some providers from current was UNCHECKED
                // so we must delete this event for them
                $r1 = array_diff($providers_current, $providers_new);
                $old_eid = null;
                if (count($r1)) {
                    foreach ($r1 as $to_be_removed) {
                        if (!empty($_POST['form_gid'])) {
                            $old_eid =  sqlQuery("SELECT pc_eid FROM openemr_postcalendar_events WHERE pc_aid=? AND pc_multiple=?", [$to_be_removed,$row['pc_multiple']]);
                        }
                        sqlQuery("DELETE FROM openemr_postcalendar_events WHERE pc_aid=? AND pc_multiple=?", [$to_be_removed,$row['pc_multiple']]);
                    }
                }

                // perform a check to see if user changed event date
                // this is important when editing an existing recurring event
                // oct-08 JRM
                if ($_POST['form_date'] == $_POST['selected_date']) {
                    // user has NOT changed the start date of the event (and not recurrtype 3)
                    if ($my_recurrtype !== 3) {
                        $event_date = $_POST['event_start_date'];
                    }
                }

                // this difference means that some providers were added
                // so we must insert this event for them
                $r2 = array_diff($providers_new, $providers_current);
                if (count($r2)) {
                    foreach ($r2 as $to_be_inserted) {
                        $args = $_POST;
                        // specify some special variables needed for the INSERT
                        $args['new_multiple_value'] = $row['pc_multiple'];
                        $args['form_provider'] = $to_be_inserted;
                        $args['event_date'] = $event_date;
                        $args['duration'] = $duration * 60;
                        $args['recurrspec'] = $recurrspec;
                        $args['starttime'] = $starttime;
                        $args['endtime'] = $endtime;
                        $args['locationspec'] = $locationspec;
                        $args['followup_interval'] = $keptFollowup;
                        $args['sharing'] = $row['pc_sharing'];
                        $new_eid = InsertEvent($args, 'general', $keptAuthor);
                    }
                }

                if (!is_null($old_eid) && !empty($old_eid)) {
                   // update group encounter is connected to event.
                    sqlQuery("UPDATE form_groups_encounter SET appt_id = ? WHERE appt_id = ?", [$new_eid, $old_eid['pc_eid']]);
                }

                $authUserID = $session->get('authUserID');
                // after the two diffs above, we must update for remaining providers
                // those who are intersected in $providers_current and $providers_new
                foreach ($_POST['form_provider'] as $provider) {
                    QueryUtils::sqlStatementThrowException(
                        "UPDATE openemr_postcalendar_events SET
                        pc_followup_interval = NULLIF(COALESCE(IF(pc_sharing <=> ?, ?, NULL), IF(CAST(COALESCE(NULLIF(pc_pid, ''), '0') AS SIGNED) = ?, pc_followup_interval, '')), ''),
                        pc_catid = ?,
                        pc_pid = ?,
                        pc_title = ?,
                        pc_time = NOW(),
                        pc_hometext = ?,
                        pc_room = ?,
                        pc_informant = IF(pc_sharing IN (1, 3), ?, pc_informant),
                        pc_eventDate = ?,
                        pc_endDate = ?,
                        pc_duration = ?,
                        pc_recurrtype = ?,
                        pc_recurrspec = ?,
                        pc_startTime = ?,
                        pc_endTime = ?,
                        pc_alldayevent = ?,
                        pc_apptstatus = ?,
                        pc_prefcatid = ?,
                        pc_facility = ?,
                        pc_billing_location = ?
                        WHERE pc_aid = ? AND pc_multiple = ?",
                        [
                            // Before pc_pid changes: assignments run in order. Without the field,
                            // the row's own follow-up stays while the patient does. A provider's row
                            // shared otherwise than the one edited (other readers) keeps its own too.
                            $row['pc_sharing'],
                            FollowupInterval::posted($followupForm),
                            FollowupInterval::postedPatientId($followupForm),
                            $_POST['form_category'],
                            \OpenEMR\Services\AppointmentService::calendarPidOrNull($_POST['form_pid']),
                            $_POST['form_title'],
                            $_POST['form_comments'],
                            $_POST['form_room'],
                            $authUserID,
                            $event_date,
                            $_POST['form_enddate'],
                            ($duration * 60),
                            $my_recurrtype,
                            serialize($recurrspec),
                            $starttime,
                            $endtime,
                            $_POST['form_allday'],
                            $_POST['form_apptstatus'],
                            $_POST['form_prefcat'],
                            (int) $_POST['facility'],
                            (int) $_POST['billing_facility'],
                            $provider,
                            $row['pc_multiple'],
                        ]
                    );
                } // foreach
            }

            // ====================================
            // single provider
            // ====================================
        } elseif (!$row['pc_multiple']) {
            if (OEGlobalsBag::getInstance()->getBoolean('select_multi_providers')) {
                $prov = $_POST['form_provider'][0];
                $_POST['form_provider'] = $prov;
            } else {
                $prov =  $_POST['form_provider'];
            }

            if ($_POST['recurr_affect'] == 'current') {
                // get the original event's repeat specs
                $origEvent = sqlQuery("SELECT pc_recurrspec FROM openemr_postcalendar_events WHERE pc_eid = ?", [$eid]);
                $oldRecurrspec = unserialize($origEvent['pc_recurrspec'], ['allowed_classes' => false]);
                $selected_date = date("Ymd", strtotime((string) $_POST['selected_date']));
                if ($oldRecurrspec['exdate'] != "") {
                    $oldRecurrspec['exdate'] .= "," . $selected_date;
                } else {
                    $oldRecurrspec['exdate'] .= $selected_date;
                }

                // mod original event recur specs to exclude this date
                    QueryUtils::sqlStatementThrowException(
                        "UPDATE openemr_postcalendar_events SET pc_recurrspec = ? WHERE pc_eid = ?",
                        [serialize($oldRecurrspec), $eid]
                    );

                // insert a new event on this date with POST form data
                $args = $_POST;
                // specify some special variables needed for the INSERT
                $args['event_date'] = $event_date;
                $args['duration'] = $duration * 60;
                // this event is forced to NOT REPEAT
                $args['form_repeat'] = "0";
                $args['days_every_week'] = "0";
                $args['recurrspec'] = $noRecurrspec;
                $args['form_enddate'] = null;
                $args['starttime'] = $starttime;
                $args['endtime'] = $endtime;
                $args['locationspec'] = $locationspec;
                $args['followup_interval'] = FollowupInterval::kept($followupForm, CurrentRequest::get()->query->getInt('eid'), true);
                $args['sharing'] = $row['pc_sharing'];
                InsertEvent($args, 'general', $keptAuthor);
            } elseif ($_POST['recurr_affect'] == 'future') {
                // mod original event to stop recurring on this date-1
                $selected_date = date("Ymd", (strtotime((string) $_POST['selected_date']) - 24 * 60 * 60));
                QueryUtils::sqlStatementThrowException(
                    "UPDATE openemr_postcalendar_events SET pc_enddate = ? WHERE pc_eid = ?",
                    [$selected_date, $eid]
                );

                // insert a new event starting on this date with POST form data
                $args = $_POST;
                // specify some special variables needed for the INSERT
                $args['event_date'] = $event_date;
                $args['duration'] = $duration * 60;
                $args['recurrspec'] = $recurrspec;
                $args['starttime'] = $starttime;
                $args['endtime'] = $endtime;
                $args['locationspec'] = $locationspec;
                $args['followup_interval'] = FollowupInterval::kept($followupForm, CurrentRequest::get()->query->getInt('eid'), true);
                $args['sharing'] = $row['pc_sharing'];
                InsertEvent($args, 'general', $keptAuthor);
            } else {
        // perform a check to see if user changed event date
        // this is important when editing an existing recurring event
        // oct-08 JRM
                if ($_POST['form_date'] == $_POST['selected_date']) {
                    // user has NOT changed the start date of the event (and not recurrtype 3)
                    if ($my_recurrtype !== 3) {
                        $event_date = $_POST['event_start_date'];
                    }
                }

                // mod the SINGLE event or ALL EVENTS in a repeating series
                // simple provider case
                QueryUtils::sqlStatementThrowException(
                    "UPDATE openemr_postcalendar_events SET
                    pc_followup_interval = NULLIF(COALESCE(?, IF(CAST(COALESCE(NULLIF(pc_pid, ''), '0') AS SIGNED) = ?, pc_followup_interval, '')), ''),
                    pc_catid = ?,
                    pc_aid = ?,
                    pc_pid = ?,
                    pc_title = ?,
                    pc_time = NOW(),
                    pc_hometext = ?,
                    pc_room = ?,
                    pc_informant = IF(pc_sharing IN (1, 3), ?, pc_informant),
                    pc_eventDate = ?,
                    pc_endDate = ?,
                    pc_duration = ?,
                    pc_recurrtype = ?,
                    pc_recurrspec = ?,
                    pc_startTime = ?,
                    pc_endTime = ?,
                    pc_alldayevent = ?,
                    pc_apptstatus = ?,
                    pc_prefcatid = ?,
                    pc_facility = ?,
                    pc_billing_location = ?
                    WHERE pc_eid = ?",
                    [
                        // Before pc_pid changes: assignments run in order. Without the field, the
                        // row's own follow-up stays while the patient does.
                        FollowupInterval::posted($followupForm),
                        FollowupInterval::postedPatientId($followupForm),
                        $_POST['form_category'],
                        $prov,
                        \OpenEMR\Services\AppointmentService::calendarPidOrNull($_POST['form_pid']),
                        $_POST['form_title'],
                        $_POST['form_comments'],
                        $_POST['form_room'],
                        $session->get('authUserID'),
                        $event_date,
                        $_POST['form_enddate'],
                        ($duration * 60),
                        $my_recurrtype,
                        serialize($recurrspec),
                        $starttime,
                        $endtime,
                        $_POST['form_allday'],
                        $_POST['form_apptstatus'],
                        $_POST['form_prefcat'],
                        (int) $_POST['facility'],
                        (int) $_POST['billing_facility'],
                        $eid,
                    ]
                );
            }
        }

        // =======================================
        // end Update Multi providers case
        // =======================================

        // EVENTS TO FACILITIES
        $e2f = (int)$eid;
        // Tell subscribers that a new multi appointment has been set
        $patientAppointmentSetEvent = new AppointmentSetEvent($_POST);
        $patientAppointmentSetEvent->eid = $e2f;  // setting the appointment id to an object
        $eventDispatcher->dispatch($patientAppointmentSetEvent, AppointmentSetEvent::EVENT_HANDLE);
    } else {
        /* =======================================================
     *                    INSERT NEW EVENT(S)
     * ======================================================*/

        $eid = InsertEventFull();
        // Tell subscribers that a new single appointment has been set
        $patientAppointmentSetEvent = new AppointmentSetEvent($_POST);
        $patientAppointmentSetEvent->eid = $eid;  // setting the appointment id to an object
        $eventDispatcher->dispatch($patientAppointmentSetEvent, AppointmentSetEvent::EVENT_HANDLE);
    }

        // done with EVENT insert/update statements

        DOBandEncounter($eid ?? null);
} elseif (!empty($_POST['form_action']) && ($_POST['form_action'] == "delete")) { //    DELETE EVENT(s)
    $appointmentService = new \OpenEMR\Services\AppointmentService();
    $appointmentService->deleteAppointment($eid, $_POST['recurr_affect'], $_POST['selected_date']);
}

// One transaction, so the Visit Lists it locks and renumbers stay locked until all of it is
// written; another save on those lists waits for it rather than leaving duplicate numbers.
$info_msg .= QueryUtils::inOuterTransaction(
    static fn(): string => $visitListEditor->afterSave(CurrentRequest::get()->request, VisitListEditor::eventId($eid), $visitListBefore)
);

if (!empty($_POST['form_action'])) {
    $closeEvent = new AppointmentDialogCloseEvent();
    $closeEvent->setDialogAction($_POST['form_action']);
    $closeEventData = ['form_action' => $_POST['form_action']];
    if (isset($eid)) {
        $closeEvent->setAppointmentId($eid);
    }
    $event = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($closeEvent, AppointmentDialogCloseEvent::EVENT_NAME);
    // listeners can stop the window from closing if they want to add any additional workflow steps
    // to the calendar appointment flow for their own workflow dialogs here they will need
    // to implement the dialog closing and duplicate the logic of what happens here in this closing event.
    if ($event->isPropagationStopped()) {
        ServiceContainer::getLogger()->debug("add_edit_event.php: event propagation stopped before closing dialog, exiting");
        exit();
    }
    // Close this window and refresh the calendar (or the patient_tracker) display.
    echo "<html>\n<body>\n<script>\n";
    if ($info_msg) {
        echo " alert(" . js_escape($info_msg) . ");\n";
    }
    // Wrap the opener-refresh chain in a try/catch so a null
    // window.opener (which is the case whenever add_edit_event.php
    // is loaded inside a dlgopen()'d modal iframe rather than a
    // window.open()'d popup -- iframes don't get an opener) cannot
    // throw and prevent the dlgclose() call below.
    //
    // Prior symptom: successful save via the nested find_appt_popup
    // "provider not available, use anyway?" confirm flow left the
    // modal white and persistent. Server-side save committed cleanly,
    // but the echoed JS threw TypeError at `window.opener.pattrk`
    // (else branch) because opener was null in the iframe context.
    // dlgclose() never fired -> modal stayed open showing the empty
    // (script-only) response body. Guard + always-close pattern fixes
    // the hang. Also caught by acceptance harness:
    // AppointmentPersistenceAcceptanceTest hits this path when
    // form_hour falls outside normal availability.
    echo " try {\n" .
      "  if (opener && !opener.closed && opener.refreshme) {\n" .
      "   opener.refreshme();\n" . // Standard calendar page refresh
      "  } else if (window.opener && window.opener.pattrk) {\n" .
      "   window.opener.pattrk.submit();\n" . // Patient flow board page refresh
      "  }\n" .
      " } catch (e) {}\n"; // opener-refresh is best-effort; never block dlgclose
    echo " dlgclose();\n";
    echo "</script>\n</body>\n</html>\n";

    exit();
}
    $repeats = 0; // if the event repeats
    $repeattype = '0';
    $repeatfreq = '0';
    $patientid = '';
if (!empty($_REQUEST['patientid'])) {
    $patientid = $_REQUEST['patientid'];
} elseif (!empty($session->get('pid'))) {
    $patientid = $session->get('pid');
}
    $patientname = null;
    $patienttitle = [];
    $pcroom = "";
    $hometext = "";
    $row = [];
    $informant = "";
    $groupid = '';
if (!empty($_REQUEST['groupid'])) {
    $groupid = $_REQUEST['groupid'];
}
    $groupname = null;
    $group_statuses = getGroupStatuses();

 // If we are editing an existing event, then get its data.
if ($eid) {
    // $row = sqlQuery("SELECT * FROM openemr_postcalendar_events WHERE pc_eid = $eid");

    $row = sqlQuery("SELECT e.*, u.fname, u.mname, u.lname " .
      "FROM openemr_postcalendar_events AS e " .
      "LEFT OUTER JOIN users AS u ON u.id = e.pc_informant " .
      "WHERE pc_eid = ?", [$eid]);
    $informant = $row['fname'] . ' ' . $row['mname'] . ' ' . $row['lname'];

    // instead of using the event's starting date, keep what has been provided
    // via the GET array, see the top of this file
    if (empty($_GET['date'])) {
        $date = $row['pc_eventDate'];
    }

    $eventstartdate = $row['pc_eventDate']; // for repeating event stuff - JRM Oct-08
    $userid = $row['pc_aid'];
    $patientid = $row['pc_pid'];
    $groupid = $row['pc_gid'];
    $starttimeh = substr((string) $row['pc_startTime'], 0, 2) + 0;
    $starttimem = substr((string) $row['pc_startTime'], 3, 2);
    $repeats = $row['pc_recurrtype'];
    $multiple_value = $row['pc_multiple'];

    // parse out the repeating data, if any
    $rspecs = unserialize($row['pc_recurrspec'], ['allowed_classes' => false]); // extract recurring data
    $repeattype = $rspecs['event_repeat_freq_type'];
    $repeatfreq = $rspecs['event_repeat_freq'];
    $repeatexdate = $rspecs['exdate']; // repeating date exceptions

    // Adjustments for repeat type 2, a particular weekday of the month.
    if ($repeats == 2) {
            $repeatfreq = $rspecs['event_repeat_on_freq'];
        $repeattype = $rspecs['event_repeat_on_num'] < 5 ? 5 : 6;
    }

    $recurrence_end_date = (is_string($row['pc_endDate']) && !Utilities::isDateEmpty($row['pc_endDate'])) ? $row['pc_endDate'] : null;
    $pcroom = $row['pc_room'];
    $hometext = $row['pc_hometext'];
    if (str_starts_with((string) $hometext, ':text:')) {
        $hometext = substr((string) $hometext, 6);
    }
} else {
      // a NEW event
      $eventstartdate = $date; // for repeating event stuff - JRM Oct-08

      //-------------------------------------
      // (CHEMED)
      // Set default facility for a new event based on the given 'userid'
    if ($userid) {
        $pc_facility = $session->get('pc_facility');
        if ($pc_facility) {
            $pref_facility = sqlFetchArray(sqlStatement(
                "
		        SELECT f.id as facility_id,
		        f.name as facility
		        FROM facility f
		        WHERE f.id = ?
	          ",
                [$pc_facility]
            ));
        } else {
            $pref_facility = sqlFetchArray(sqlStatement("
            SELECT u.facility_id,
	          f.name as facility
            FROM users u
            LEFT JOIN facility f on (u.facility_id = f.id)
            WHERE u.id = ?
            ", [$userid]));
        }
         $e2f = $pref_facility['facility_id'];
         $e2f_name = $pref_facility['facility'];
    }
}

 // If we have a patient ID, get the name and phone numbers to display.
if ($patientid) {
    $prow = sqlQuery("SELECT lname, fname, phone_home, phone_biz, DOB " .
     "FROM patient_data WHERE pid = ?", [$patientid]);
    $patientname = $prow['lname'] . ", " . $prow['fname'];
    if ($prow['phone_home']) {
        $patienttitle['phone_home'] = xl("Home Phone") . ": " . $prow['phone_home'];
    }

    if ($prow['phone_biz']) {
        $patienttitle['phone_biz'] = xl("Work Phone") . ": " . $prow['phone_biz'];
    }
}

 // If we have a group id, get group data
if ($groupid) {
    $group_data = getGroup($groupid);
    $groupname = $group_data['group_name'];
    $group_end_date = $group_data['group_end_date'];
    if (!$recurrence_end_date && $group_end_date && !Utilities::isDateEmpty($group_end_date)) {
        $recurrence_end_date = $group_end_date;// If there is no recurr end date get group's end date as default (only if group has an end date)
    }
}

 // Get the providers list. It keeps an existing appointment's own providers even if
 // they are no longer active, so saving does not move the appointment to someone else.
    $providers = AppointmentProviders::forEditor(is_numeric($eid) ? (int) $eid : 0);

 // Get event categories.
    $cres = sqlStatement("SELECT pc_catid, pc_catname, pc_recurrtype, pc_duration, pc_end_all_day " .
    "FROM openemr_postcalendar_categories where pc_active = 1 ORDER BY pc_seq");

 // Fix up the time format for AM/PM.
    $startampm = '1';
    if ($starttimeh >= 12) { // p.m. starts at noon and not 12:01
        $startampm = '2';
        if ($starttimeh > 12 && OEGlobalsBag::getInstance()->get('time_display_format') == 1) {
            $starttimeh -= 12;
        }
    }

    ?>
<?php
 // Read the event categories, generate their options list, and get
 // the default event duration from them if this is a new event.
 $cattype = 0;
if (!empty($_GET['prov']) && ($_GET['prov'] == true)) {
    $cattype = 1;
}

if ($_GET['group'] == true) {
    $cattype = 3;
}

$visitListForm = $visitListEditor->form($cattype, VisitListEditor::eventId($eid), $row, CurrentRequest::get()->query, $date);
$visitListMode = $visitListForm->active;
$visitListHidden = $visitListForm->hiddenClass();

$cres = sqlStatement("SELECT pc_catid, pc_cattype, pc_catname, " .
"pc_recurrtype, pc_duration, pc_end_all_day " .
"FROM openemr_postcalendar_categories where pc_active = 1 ORDER BY pc_seq");
$catoptions = "";
$prefcat_options = "    <option value='0'>-- " . xlt("None{{Category}}") . " --</option>\n";
$thisduration = 0;
if ($eid) {
    $thisduration = $row['pc_alldayevent'] ? 1440 : round($row['pc_duration'] / 60);
}

// Build the durations array and category options from the database.
$durationsJson = [];
while ($crow = sqlFetchArray($cres)) {
    $duration = round($crow['pc_duration'] / 60);
    if ($crow['pc_end_all_day']) {
        $duration = 1440;
    }

    // This section is to build the list of preferred categories:
    if ($duration) {
        $prefcat_options .= "    <option value='" . attr($crow['pc_catid']) . "'";
        if ($eid) {
            if ($crow['pc_catid'] == $row['pc_prefcatid']) {
                $prefcat_options .= " selected";
            }
        }

        $prefcat_options .= ">" . text(xl_appt_category($crow['pc_catname'])) . "</option>\n";
    }

    if ($crow['pc_cattype'] != $cattype) {
        continue;
    }

    $durationsJson[(int)$crow['pc_catid']] = $duration;
    $catoptions .= "    <option value='" . attr($crow['pc_catid']) . "'";
    if ($eid) {
        if ($crow['pc_catid'] == $row['pc_catid']) {
            $catoptions .= " selected";
        }
    } else {
        if ($crow['pc_catid'] == $default_catid) {
            $catoptions .= " selected";
            $thisduration = $duration;
        }
    }

    $catoptions .= ">" . text(xl_appt_category($crow['pc_catname'])) . "</option>\n";
}
$thisduration = $visitListMode ? 0 : $thisduration;
?>
<!-- Configuration object: pass PHP values to external JS (Issue #8057) -->
<script>
<?php require OEGlobalsBag::getInstance()->getSrcDir() . "/formatting_DateToYYYYMMDD_js.js.php" ?>

var mypcc = <?php echo OEGlobalsBag::getInstance()->getInt('phone_country_code'); ?>;

<?php
$addEditEventConfig = [
    'durations' => $durationsJson,
    'timeDisplayFormat' => OEGlobalsBag::getInstance()->getInt('time_display_format'),
    'dateDisplayFormat' => OEGlobalsBag::getInstance()->getInt('date_display_format'),
    'webRoot' => OEGlobalsBag::getInstance()->getWebRoot(),
    'eid' => $eid,
    'userId' => $userid,
    'visitList' => $visitListMode,
    'visitListBlock' => $visitListForm->blockWarning,
    'visitListPastBlock' => $visitListForm->pastBlock,
    'translations' => [
        'patientSearch' => xl('Patient Search'),
        'groupSearch' => xl('Group Search'),
        'availableAppointments' => xl('Available Appointments Calendar'),
        'noProvider' => xl('Choose a provider first. The provider list is empty when no provider is active.'),
        'last' => xl('Last'),
        'occurNames' => [
            xl('1st{{nth}}'),
            xl('2nd{{nth}}'),
            xl('3rd{{nth}}'),
            xl('4th{{nth}}'),
        ],
        'weekDays' => array_map(
            static fn(DayOfWeek $d): string => $d->label(),
            DayOfWeek::cases(),
        ),
    ],
];
?>
window.addEditEventConfig = <?php echo json_encode($addEditEventConfig); ?>;
<?php require(OEGlobalsBag::getInstance()->getSrcDir() . "/restoreSession.php"); ?>
</script>

<!-- Extracted JS functions (Issue #8057) — loaded before event dispatch
     so that RENDER_JAVASCRIPT listeners can call these functions immediately -->
<script src="add_edit_event.js?v=<?php echo OEGlobalsBag::getInstance()->getString('v_js_includes'); ?>"></script>
<script src="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot()); ?>/library/js/calendarVisitListBlock.js?v=<?php echo attr_url(OEGlobalsBag::getInstance()->getString('v_js_includes')); ?>"></script>

<!-- Event listener dispatch (must remain inline for PHP event system) -->
<script>
<?php
$eventDispatcher->dispatch(new AppointmentRenderEvent($row), AppointmentRenderEvent::RENDER_JAVASCRIPT);
?>
</script>
<style>
    body {
        overflow-x: hidden;
    }
    @media (max-width: 768px) {
        body {
            margin-bottom: 15px;
        }
    }
</style>
</head>
<body class="add-edit-event">
<div class="container-fluid">
<nav class='mb-3'>
    <?php
        $provider_class = '';
        $group_class = '';
        $normal = '';
    if (!empty($_GET['prov']) && ($_GET['prov'] == true)) {
        $provider_class = " active ";
    } elseif ($_GET['group'] == true) {
        $group_class = " active";
    } else {
        $normal = " active";
    }

        $eid     = filter_input(INPUT_GET, 'eid', FILTER_VALIDATE_INT) ?: 0;
        $startm  = filter_input(INPUT_GET, 'startampm', FILTER_VALIDATE_INT) ?: 0;
        $starth  = filter_input(INPUT_GET, 'starttimeh', FILTER_VALIDATE_INT) ?: 0;
        $uid     = filter_input(INPUT_GET, 'userid', FILTER_VALIDATE_INT) ?: 0;
        $starttm = filter_input(INPUT_GET, 'starttimem', FILTER_VALIDATE_INT) ?: 0;
        $dt      = filter_input(INPUT_GET, 'date') ?: '';
        $cid     = filter_input(INPUT_GET, 'catid', FILTER_VALIDATE_INT) ?: 0;

        $tabParams = array_filter([
            'eid'        => $eid,
            'startampm'  => $startm,
            'starttimeh' => $starth,
            'userid'     => $uid,
            'starttimem' => $starttm,
            'date'       => $dt,
            'catid'      => $cid,
        ]);
        $baseQuery = http_build_query($tabParams);
        ?>
    <ul class="nav nav-tabs nav-fill text-body">
        <li class="nav-item">
            <a class="nav-link<?php echo $normal;?>" href="add_edit_event.php?<?php echo attr($baseQuery);?>"><?php echo xlt('Patient');?></a>
        </li>
        <li class="nav-item">
            <a class="nav-link<?php echo $provider_class;?>" href="add_edit_event.php?prov=true&<?php echo attr($baseQuery);?>"><?php echo xlt('Provider');?></a>
        </li>
        <?php if ($have_group_global_enabled) :?>
            <li class="nav-item">
                <a class="nav-link<?php echo $group_class ;?>" href="add_edit_event.php?group=true&<?php echo attr($baseQuery);?>"><?php echo xlt('Group');?></a>
            </li>
        <?php endif ?>
    </ul>
</nav> <!-- nav-group -->
<?php
$form_id = 'theform';
if (!empty($_GET['prov']) && ($_GET['prov'] == true)) {
    $form_id = 'theform_prov';
} elseif ($_GET['group'] == true) {
    $form_id = 'theform_groups';
}
?>
<form role="form" method='post' name='<?php echo attr($form_id); ?>' id='<?php echo attr($form_id); ?>' action='add_edit_event.php?eid=<?php echo attr_url($eid) ?>'>

<!-- ViSolve : Requirement - Redirect to Create New Patient Page -->
<input type='hidden' size='2' name='resname' value='empty' />
<?php
if (!empty($_POST["resname"]) && ($_POST["resname"] == "noresult")) {
    echo '
<script>
    // refresh and redirect the parent window
    if (!opener.closed && opener.refreshme) opener.refreshme();
    top.restoreSession();
    opener.document.location="../../new/new.php";
    // Close the window
    dlgclose();
</script>';
}
$classprov = 'current';
$classpati = '';
?>
<!-- ViSolve : Requirement - Redirect to Create New Patient Page -->
<input type="hidden" name="form_action" id="form_action" value="" />
<input type="hidden" name="recurr_affect" id="recurr_affect" value="" />
<!-- used for recurring events -->
<input type="hidden" name="selected_date" id="selected_date" value="<?php echo attr($date); ?>" />
<input type="hidden" name="event_start_date" id="event_start_date" value="<?php echo attr($eventstartdate); ?>" />
<!-- Following added by epsdky 2016 (details in commit) -->
<input type="hidden" name="old_repeats" id="old_repeats" value="<?php echo attr($repeats); ?>" />
<input type="hidden" name="rt2_flag2" id="rt2_flag2" value="<?php echo attr($rspecs['rt2_pf_flag'] ?? '0'); ?>" />
<!-- End of addition by epsdky -->
<div class="form-row mx-2">
    <div class="col-sm form-group">
        <label for='form_category'><?php echo xlt('Category'); ?>:</label>
        <select class='form-control' name='form_category' id='form_category' onchange='set_category()'>
            <?php echo $catoptions ?>
        </select>
    </div>
    <div class="col-sm form-group">
        <label for='form_title'><?php echo xlt('Title'); ?>:</label>
        <input class="form-control" type='text' size='10' name='form_title' id='form_title' value='<?php echo attr($row['pc_title'] ?? ''); ?>' title='<?php echo xla('Event title'); ?>' />
    </div>
</div>
<div class="form-row mx-2">
    <div class="col-sm form-group">
        <label for="facility"><?php echo xlt('Facility'); ?>:</label>
        <select class="form-control" name="facility" id="facility">
            <?php
            $facils = getUserFacilities($session->get('authUserID'));
            $qsql = sqlStatement("SELECT id, name FROM facility WHERE service_location != 0");
            while ($facrow = sqlFetchArray($qsql)) {
                if (!empty($session->get('authorizedUser')) || in_array($facrow, $facils)) {
                    $selected = ($facrow['id'] == $e2f) ? 'selected="selected"' : '';
                    echo "<option value='" . attr($facrow['id']) . "' $selected>" . text($facrow['name']) . "</option>";
                } else {
                    $selected = (!empty($e2f) && ($facrow['id'] == $e2f)) ? 'selected="selected"' : '';
                    echo "<option value='" . attr($facrow['id']) . "' $selected>" . text($facrow['name']) . "</option>";
                }
            }
            ?>
        </select>
    </div>
    <div class="col-sm form-group">
    <label for="billing_facility"><?php echo xlt('Billing Facility'); ?>:</label>
        <?php
        billing_facility('billing_facility', ($row['pc_billing_location'] ?? null));
        ?>
    </div>
</div>
<?php
if (empty($_GET['prov']) && empty($_GET['group'])) { ?>
    <div class="jumbotron jumbotron-fluid px-2 py-2 my-2" id="patient_details">
        <div class="form-group">
            <label for="form_patient"><?php echo xlt('Patient'); ?>:</label>
            <input class='form-control' type='text' name='form_patient' id="form_patient" style='cursor:pointer;' placeholder='<?php echo xla('Click to select'); ?>' value='<?php echo is_null($patientname) ? '' : attr($patientname); ?>' onclick='sel_patient()' title='<?php echo xla('Click to select patient'); ?>' />
            <input type='hidden' name='form_pid' value='<?php echo attr($patientid) ?>' />

            <!-- Patient phone numbers -->
            <div>
        <span class="infobox text-danger" style='font-size: 0.75rem'>
        <?php
        foreach ($patienttitle as $value) {
            if ($value !== "") {
                echo text(trim($value));
            }
            if (count($patienttitle) > 1) {
                echo "<br />";
            }
        }
        ?>
        </span>
            </div>
            <?php
                // This invokes render below patient listener.
                $eventDispatcher->dispatch(new AppointmentRenderEvent($row), AppointmentRenderEvent::RENDER_BELOW_PATIENT);
            ?>
        </div>
    </div> <!-- End Jumbotron !-->
    <?php
    // DOB is important for the clinic, so if it's missing give them a chance
    // to enter it right here.  We must display or hide this row dynamically
    // in case the patient-select popup is used.
    $patient_dob = trim($prow['DOB'] ?? '');
    $is_group = $groupname;
    $dobstyle = (!empty($prow) && (!$patient_dob || substr($patient_dob, 5) === '00-00') && !$is_group) ?
        '' : 'none';
    ?>
    <div class="form-row mx-2" id='dob_row' style='display: <?php echo $dobstyle ?>'>
        <div class="col-sm form-group">
            <span class="text-danger"><?php echo xlt('DOB is missing, please enter if possible'); ?>:</span>
            <input class="form-control datepicker" type='text' size='10' name='form_dob' id='form_dob' title='<?php echo xla('yyyy-mm-dd date of birth'); ?>' />
        </div>
    </div>
<?php } ?>
<?php
if ($_GET['group'] === true && $have_group_global_enabled) { ?>
    <div class="form-row mx-2" id="group_details">
        <div class="col-sm form-group">
            <label for='form_group'><?php echo xlt('Group'); ?>:</label>
            <input class='form-control' type='text' size='10' name='form_group' id="form_group" style='cursor:pointer;cursor:hand' placeholder='<?php echo xla('Click to select'); ?>' value='<?php echo is_null($groupname) ? '' : attr($groupname); ?>' onclick='sel_group()' title='<?php echo xla('Click to select group'); ?>' readonly />
            <input type='hidden' name='form_gid' value='<?php echo attr($groupid) ?>' />
        </div>
        <div class="col-sm form-group" style='font-size: 0.75rem'>
            <span class="infobox">
            <?php
            foreach ($patienttitle as $value) {
                if ($value !== "") {
                    echo text(trim($value));
                }
                if (count($patienttitle) > 1) {
                    echo "<br />";
                }
            }
            ?>
            </span>
        </div>
    </div>
<?php } ?>
<div class="form-row mx-2">
    <div class="col-sm form-group">
     <label for="provd">
        <?php if ($_GET['group'] == true) {
            echo xlt('Coordinating Counselors');
        } else {
            echo xlt('Provider');
        } ?>:
     </label>
    <?php
    // =======================================
    // multi providers
    // =======================================
    if (OEGlobalsBag::getInstance()->getBoolean('select_multi_providers')) {
        //  there are two possible situations: edit and new record
        $providers_array = [];
        // this is executed only on edit ($eid)
        if ($eid) {
            if ($multiple_value) {
                // find all the providers around multiple key
                $qall = sqlStatement("SELECT pc_aid AS providers FROM openemr_postcalendar_events WHERE pc_multiple = ?", [$multiple_value]);
                while ($r = sqlFetchArray($qall)) {
                    $providers_array[] = $r['providers'];
                }
            } else {
                $qall = sqlStatement("SELECT pc_aid AS providers FROM openemr_postcalendar_events WHERE pc_eid = ?", [$eid]);
                $providers_array = sqlFetchArray($qall);
            }
        }
        // build the selection tool
        echo "<select class='form-control' name='form_provider[]' id='provd' multiple='multiple' size='5' >";
        foreach ($providers as $urow) {
            echo "    <option value='" . attr((string) $urow['id']) . "'";
            if ($userid) {
                if (in_array($urow['id'], $providers_array) || ($urow['id'] == $userid)) {
                    echo " selected";
                }
            }
            echo ">" . text($urow['lname']);
            if ($urow['fname'] !== '') {
                echo ", " . text($urow['fname']);
            }
            echo ($urow['active'] ? '' : ' (' . xlt('Inactive') . ')') . "</option>\n";
        }

        echo '</select>';

    // =======================================
    // single provider
    // =======================================
    } else {
        if ($eid) {
            // get provider from existing event
            $qprov = sqlStatement("SELECT pc_aid FROM openemr_postcalendar_events WHERE pc_eid = ?", [$eid]);
            $provider = sqlFetchArray($qprov);
            $defaultProvider = $provider['pc_aid'];
        } else {
          // default to the currently logged-in user
            $defaultProvider = $session->get('authUserID');
            $pc_username = $session->get('pc_username');
          // or, if we have chosen a provider in the calendar, default to them
          // choose the first one if multiple have been selected
            if (is_array($pc_username ?? null)) {
                if (count($pc_username) >= 1) {
                    // get the numeric ID of the first provider in the array
                    $firstProvider = sqlFetchArray(sqlStatement("select id from users where username=?", [$pc_username[0]]));
                    $defaultProvider = $firstProvider['id'] ?? '';
                }
            }
          // if we clicked on a provider's schedule to add the event, use THAT.
            if ($userid) {
                $defaultProvider = $userid;
            }
        }
        echo "<select class='form-control' name='form_provider' id='provd'>";
        foreach ($providers as $urow) {
            echo "    <option value='" . attr((string) $urow['id']) . "'";
            if ($urow['id'] == $defaultProvider) {
                echo " selected";
            }
            echo ">" . text($urow['lname']);
            if ($urow['fname'] !== '') {
                echo ", " . text($urow['fname']);
            }
            echo ($urow['active'] ? '' : ' (' . xlt('Inactive') . ')') . "</option>\n";
        }
        echo "</select>";
    }
    ?>
     </div>
 </div> <!-- Done with providers now scheduling -->
<?php
    // Check if repeat is using the new 'days every week' mechanism.
function isDaysEveryWeek($repeat): bool
{
    return in_array($repeat, [3, '3'], true);
}
    // Check if using the regular repeat mechanism.
function isRegularRepeat($repeat): bool
{
    return in_array($repeat, [1, '1', 2, '2'], true);
}
    /*
    If the appointment was set with the regular (old) repeat mechanism (using 'every', 'every 2', etc.), then will be
    checked when editing and will select the proper recurrence pattern. If using the new repeat mechanism, then only that box (and the proper set
    days) will be checked. That's why I had to add the functions 'isRegularRepeat' and 'isDaysEveryWeek', to check which
    repeating mechanism is being used, and load settings accordingly.
    */
?>
<div class="jumbotron jumbotron-fluid px-3 py-4 my-2">
    <div class="form-row mb-sm-2">
        <div class='col-sm-2 form-check form-check-inline<?php echo attr($visitListHidden); ?>'>
            <input type='radio' class='form-check-input' name='form_allday' onclick='set_allday()' value='1' id='rballday1'<?php echo ($thisduration == 1440) ? " checked" : ""; ?> />
            <label for="rballday1" class='form-check-label' id='tdallday1'><?php echo xlt('All day event'); ?></label>
        </div>
        <label class='<?php echo $visitListMode ? 'col-sm-2' : 'col-sm'; ?> col-form-label' for='form_date'><?php echo xlt('Date'); ?>:</label>
        <input class="col-sm-2 form-control datepicker" type='text' size='10' name='form_date' id='form_date' value='<?php echo attr(oeFormatShortDate($date)) ?>' title='<?php echo xla('event date or starting date'); ?>' onchange='dateChanged()' />
        <div class='col-sm form-check form-check-inline<?php echo attr($visitListHidden); ?>'>
            <input class="form-check-input" type='radio' name='form_allday' onclick='set_allday()' value='0' id='rballday2'<?php echo ($thisduration != 1440) ? " checked " : ""; ?> />
            <label class="form-check-label" for="rballday2" id='tdallday2'><?php echo xlt('Time'); ?></label>
        </div>
        <input class='col-sm form-control<?php echo attr($visitListHidden); ?>' type='text' size='2' name='form_hour' value='<?php echo attr($starttimeh) ?>' title='<?php echo xla('Event start time'); ?>' />
        <input class='col-sm form-control<?php echo attr($visitListHidden); ?>' type='text' size='2' name='form_minute' value='<?php echo attr($starttimem) ?>' title='<?php echo xla('Event start time'); ?>' />
        <?php if (OEGlobalsBag::getInstance()->get('time_display_format') == 1) : ?>
        <select class='input-sm<?php echo attr($visitListHidden); ?>' name='form_ampm' title='<?php echo xla("Note: 12:00 noon is PM, not AM"); ?>'>
            <option value='1'><?php echo xlt('AM'); ?></option>
            <option value='2'<?php echo ($startampm == '2') ? " selected" : ""; ?>><?php echo xlt('PM'); ?></option>
        </select>
        <?php endif ?>
        <label class='col-sm col-form-label<?php echo attr($visitListHidden); ?>' id='tdallday4'><?php echo xlt('duration'); ?></label>
        <input class="col-sm form-control<?php echo attr($visitListHidden); ?>" id='tdallday5' type='text' size='4' name='form_duration' value='<?php echo attr($thisduration) ?>' title='<?php echo xla('Event duration in minutes'); ?>' />
    </div>
    <?php echo ServiceContainer::getTwig()->render('calendar/add_edit_event/visit_list_fields.html.twig', ['form' => $visitListForm]); ?>
    <div class="form-row mb-sm-2<?php echo attr($visitListHidden); ?>">
        <div class="col-sm form-check-inline">
            <input class='form-check-input' type='checkbox' name='form_repeat' id="form_repeat" onclick='set_repeat(this)' value='1'<?php echo (isRegularRepeat($repeats)) ? " checked" : ""; ?>/>
            <label class='form-check-label' id='tdrepeat1'><?php echo xlt('Repeats'); ?></label>
        </div>
        <input type='hidden' name='form_repeat_exdate' id='form_repeat_exdate' value='<?php echo attr($repeatexdate ?? ''); ?>' />
        <!-- dates excluded from the repeat -->
        <select class='col-sm form-control form-control-sm' name='form_repeat_freq' title='<?php echo xla('Every, every other, every 3rd, etc.'); ?>'>
            <?php
            // Added options for 7th, 8th, and 9th.
            $repeatOptions = [1 => xl('every'), 2 => xl('2nd{{every}}'), 3 => xl('3rd{{every}}'), 4 => xl('4th{{every}}'), 5 => xl('5th{{every}}'), 6 => xl('6th{{every}}'), 7 => xl('7th{{every}}'), 8 => xl('8th{{every}}'), 9 => xl('9th{{every}}') ];

            foreach ($repeatOptions as $key => $value) {
                echo "<option value='" . attr($key) . "'";
                if ($key == $repeatfreq && isRegularRepeat($repeats)) {
                    echo " selected";
                }
                echo ">" . text($value) . "</option>\n";
            }
            ?>
        </select>
        <select class='col-sm form-control form-control-sm' name='form_repeat_type'>
            <?php
            // See common.api.php for these. Options 5 and 6 will be dynamically filled in
            // when the start date is set.
            foreach ([0 => xl('day'), 4 => xl('workday'), 1 => xl('week'), 2 => xl('month'), 3 => xl('year'), 5 => '?', 6 => '?'] as $key => $value) {
                echo "<option value='" . attr($key) . "'";
                if ($key == $repeattype && isRegularRepeat($repeats)) {
                    echo " selected";
                }
                echo ">" . text($value) . "</option>\n";
            }
            ?>
        </select>
        <label class='col-sm col-form-label' id='tdrepeat2'><?php echo xlt('until date'); ?></label>
        <input class="col-sm form-control form-control-sm datepicker" type='text' size='10' name='form_enddate' id='form_enddate' value='<?php echo attr(oeFormatShortDate($recurrence_end_date ?? '')) ?>' title='<?php echo xla('last date of this event'); ?>' />
        <?php
        if (!empty($repeatexdate)) {
            $tmptitle = "The following dates are excluded from the repeating series";
            if ($multiple_value) {
                $tmptitle .= " for one or more providers:\n";
            } else {
                $tmptitle .= "\n";
            }
            $max = OEGlobalsBag::getInstance()->getInt('number_of_ex_appts_to_show');
            $exdates = explode(",", (string) $repeatexdate);
            if (!empty($exdates)) {
                $exdates = array_slice($exdates, 0, $max, true);
            }
            foreach ($exdates as $exdate) {
                $tmptitle .= date("d M Y", strtotime($exdate)) . "\n";
            }
            echo "<a href='#' title='" . attr($tmptitle) . "' alt='" . attr($tmptitle) . "'><img src='../../pic/warning.gif' title='" . attr($tmptitle) . "' alt='*!*' class='border-0'/></a>";
        }
        ?>
    </div>
    <!-- Days of Week -->
    <div class="form-row<?php echo attr($visitListHidden); ?>" id="days_every_week_row">
        <div class="col-sm-4 form-check-inline">
            <input class="form-check-input" type='checkbox' id='days_every_week' name='days_every_week' onclick='set_days_every_week()' <?php echo (isDaysEveryWeek($repeats)) ? " checked" : ""; ?>/>
            <label class="form-check-label" for="days_every_week" id="days_label"><?php echo xlt('Days Of Week') . ": "; ?></label>
        </div>
        <div class="col-sm input-group" id="days">
            <?php
            $weekdays = [
                1 => xl('Su{{Sunday}}'),
                2 => xl('Mo{{Monday}}'),
                3 => xl('Tu{{Tuesday}}'),
                4 => xl('We{{Wednesday}}'),
                5 => xl('Th{{Thursday}}'),
                6 => xl('Fr{{Friday}}'),
                7 => xl('Sa{{Saturday}}')
            ];
            foreach ($weekdays as $key => $value) {
                $key_attr = attr($key);
                $value_text = text($value);
                $checked = (in_array($key, explode(',', (string) $repeatfreq)) && isDaysEveryWeek($repeats)) ? "checked" : "";
                $html = <<<HTML
                <div class="form-check-inline">
                    <input class="form-check-input" type="checkbox" name="day_$key_attr" id="day_$key_attr" $checked>
                    <label class="form-check-label" for="day_$key_attr">
                        $value_text
                    </label>
                </div>
                HTML;
                echo $html;
            }
            ?>
        </div>
    </div>
</div>
<div class="form-row mx-2">
    <div class="col-sm form-group">
        <label id='title_apptstatus'><?php echo xlt('Status'); ?>:</label>
        <label id='title_prefcat' class='font-weight-bold' style='display:none'>
            <?php echo xlt('Exclusive Category'); ?>:
            <i class="text-muted font-weight-normal ml-1"><?php echo xlt('(If selected, you will only be shown as available for this category)'); ?></i>
        </label>
        <?php
        if ($_GET['group'] != true) {
            generate_form_field(['data_type' => 1, 'field_id' => 'apptstatus', 'list_id' => 'apptstat', 'empty_title' => 'SKIP'], ($row['pc_apptstatus'] ?? null));
        } else {
            generate_form_field(['data_type' => 1, 'field_id' => 'apptstatus', 'list_id' => 'groupstat', 'empty_title' => 'SKIP'], ($row['pc_apptstatus'] ?? null));
        }
        ?>
        <!-- The following list will be invisible unless this is an In Office
         event, in which case form_apptstatus (above) is to be invisible. -->
        <select class='form-control form-control-sm' name='form_prefcat' style='display:none' title='<?php echo xla('Preferred Event Category'); ?>'>
            <?php echo $prefcat_options ?>
        </select>
    </div>

<?php
if (empty($_GET['prov'])) { ?>
    <div class="col-sm form-group">
        <label><?php echo xlt('Room Number'); ?>:</label>
        <?php
            echo generate_select_list('form_room', 'patient_flow_board_rooms', $pcroom, xl('Room Number'));
        ?>
    </div>
    <?php } ?>
</div><!-- status row -->
<?php
echo ServiceContainer::getTwig()->render('calendar/add_edit_event/comments_fields.html.twig', [
    'comments' => $hometext,
    // Left off (and not taken on save) for a private or busy-only appointment the user can't see the details of.
    // Decided on the row shown, so a save in between can't show a newer one the user may not see.
    'showFollowupInterval' => $cattype === 0 && OEGlobalsBag::getInstance()->getBoolean('gbl_appt_followup_interval')
        && (!$eid || AppointmentSharing::seenBy($row['pc_sharing'] ?? null, $row['pc_informant'] ?? null, is_scalar($session->get('authUserID')) ? (string) $session->get('authUserID') : '')),
    'followupInterval' => $row['pc_followup_interval'] ?? null,
    'followupIntervalMaxLength' => FollowupInterval::MAX_LENGTH,
    'followupChoices' => FollowupInterval::choices(),
]);
?>
<?php
    // This invokes render below patient listener.
    $eventDispatcher->dispatch(new AppointmentRenderEvent($row), AppointmentRenderEvent::RENDER_BEFORE_ACTION_BAR);
?>
<div class="form-row mx-2">
    <div id="recurr_popup" class="col-sm input-group alert bg-warning text-left" style="display: none; position: relative; max-width: 400px;">
        <p class="lead small font-weight-bold" style="font-size: 16px;"><?php echo xlt('Option one, apply the changes to only the Current event. Option two, apply to this event and all Future occurrences or lastly, apply to All event occurrences?') ?></p>
        <br />
        <?php if (OEGlobalsBag::getInstance()->getBoolean('submit_changes_for_all_appts_at_once')) {?>
            <input type="button" class="btn btn-primary" name="all_events" id="all_events" value="<?php echo xla('All'); ?>" />
        <?php } ?>
        <input type="button" class="btn btn-primary" id="recurr_cancel" value="<?php echo xla('Cancel'); ?>" />
        <input type="button" class="btn btn-primary" id="future_events" value="<?php echo xla('Future'); ?>" />
        <input type="button" class="btn btn-primary" id="current_event" value="<?php echo xla('Current'); ?>" />
    </div>
</div>
<div class="form-row mx-2 mt-3">
    <input class="col-sm mx-sm-2 my-2 my-sm-auto btn btn-primary" type='button' name='form_save' id='form_save' value='<?php echo xla('Save'); ?>' />
    <?php if (!(OEGlobalsBag::getInstance()->getBoolean('select_multi_providers')) && !$visitListMode) { // multi providers appt is not supported by check slot avail window, so skip ?>
        <input class="col-sm mx-sm-2 my-2 my-sm-auto btn btn-secondary" type='button' id='find_available' value='<?php echo xla('Find Available{{Provider}}'); ?>' />
    <?php } ?>
    <input class="col-sm mx-sm-2 my-2 my-sm-auto btn btn-danger" type='button' name='form_delete' id='form_delete' value='<?php echo xla('Delete'); ?>'<?php echo (!$eid) ? " disabled" : ""; ?> />
    <input class="col-sm mx-sm-2 my-2 my-sm-auto btn btn-secondary" type='button' id='cancel' onclick="dlgclose()" value='<?php echo xla('Cancel'); ?>' />
    <input class="col-sm mx-sm-2 my-2 my-sm-auto btn btn-secondary" type='button' name='form_duplicate' id='form_duplicate' value='<?php echo xla('Create Duplicate'); ?>' />
</div>
<?php echo ServiceContainer::getTwig()->render('calendar/add_edit_event/last_update.html.twig', [
    'informant' => $informant,
    'time' => $row['pc_time'] ?? '',
    'owned' => !AppointmentSharing::isShared($row['pc_sharing'] ?? null),
]); ?>

</form><!-- This ends our form. The rest is action items-->

</div> <!-- top container wrapper -->

<!-- form support functions-->
<script>
set_allday();
set_repeat();
set_days_every_week();
/* and get it on with some javascript */
$(function () {
    $("#form_save").click(function (e) {
        validateform(e, "save");
    });
    $("#form_duplicate").click(function (e) {
        validateform(e, "duplicate");
    });
    $("#find_available").click(function () {
        find_available('');
    });
    $("#form_delete").click(function () {
        deleteEvent();
    });
    // buttons affecting the modification of a repeating event
    $("#all_events").click(function () {
        $("#recurr_affect").val("all");
        EnableForm();
        SubmitForm();
    });
    $("#future_events").click(function () {
        $("#recurr_affect").val("future");
        EnableForm();
        SubmitForm();
    });
    $("#current_event").click(function () {
        $("#recurr_affect").val("current");
        EnableForm();
        SubmitForm();
    });
    $("#recurr_cancel").click(function () {
        $("#recurr_affect").val("");
        EnableForm();
        HideRecurrPopup();
    });

    // Initialize repeat options.
    dateChanged();

    $('.datepicker').datetimepicker({
        <?php $datetimepicker_timepicker = false; ?>
        <?php $datetimepicker_showseconds = false; ?>
        <?php $datetimepicker_formatInput = true; ?>
        <?php require(OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'); ?>
        <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
    });
    // add wanted classes to api generated elements.
    $("#form_apptstatus").addClass('form-control-sm');
    $("#form_room").addClass('form-control-sm');
    $(".current a").addClass('active');

    /* Form init functions */
    <?php if ($eid) { ?>
        set_display();
    <?php } else { ?>
        set_category();
    <?php } ?>
});

function are_days_checked(){
    var days = document.getElementById("days").getElementsByTagName('input');
    var counter = 0;
    for(var i=0; i < days.length; i++){
       if(days[i].checked){
           counter++;
       }
    }
    return counter;
}

/*
* validation on the form with new client side validation (using validate.js).
* this enable to add new rules for this form in the pageValidation list.
* */
var collectvalidation = <?php echo $collectthis; ?>;
function validateform(event,value){
    let allDay = document.getElementById('rballday1').checked;
    let catValue = document.forms[0].form_category.value;
    let isInOffice = catValue == IN_OFFICE_CAT_ID;
    let isOutOfOffice = catValue == OUT_OF_OFFICE_CAT_ID;
    collectvalidation.form_hour = {
        numericality: {
            onlyInteger: true,
            greaterThanOrEqualTo: 0,
            lessThanOrEqualTo: 23,
            message: "must have a valid hour (0-23)"
        },
        presence: {
            allowEmpty: false,
            message: "Hour is required"
        }
    };

    collectvalidation.form_minute = {
        numericality: {
            onlyInteger: true,
            greaterThanOrEqualTo: 0,
            lessThanOrEqualTo: 59,
            message: "must have a valid minute (0-59)"
        },
        presence: {
            allowEmpty: false,
            message: "Minute is required"
        }
    };

    if (allDay == true || isInOffice == true || isOutOfOffice == true || addEditEventConfig.visitList) {
        collectvalidation.form_duration ={};
    } else {
    collectvalidation.form_duration = {
        numericality: {
            onlyInteger: true,
            greaterThan: 0,
            message: "Must be a positive number"
        },
        presence: {
            allowEmpty: false,
            message: "Duration is required"
        }
    };
    }

    $('#form_save').attr('disabled', true);
    //Make sure if days_every_week is checked that at least one weekday is checked.
    if($('#days_every_week').is(':checked') && !are_days_checked()){
        alert(<?php echo xlj("Must choose at least one day!"); ?>);
        $('#form_save').attr('disabled', false);
        return false;
    }

    <?php if (!OEGlobalsBag::getInstance()->getBoolean('allow_early_check_in')) { ?>
        //Prevent from user to change status to Arrive before the time
        //Dependent in globals setting - allow_early_check_in
        if($('#form_apptstatus').val() == '@' && new Date(DateToYYYYMMDD_js($('#form_date').val())).getTime() > new Date().getTime()){
            alert(<?php echo xlj("You can not change status to 'Arrive' before the appointment's time."); ?>);
            $('#form_save').attr('disabled', false);
            return false;
        }
    <?php } ?>

    //add rule if choose repeating event
    if ($('#form_repeat').is(':checked') || $('#days_every_week').is(':checked')){

        var format = '<?php echo DateFormatRead('validateJS'); ?>';

        collectvalidation.form_enddate = {
            datetime: {
                dateOnly: true,
                earliest: $('#form_date').val(),
                format: format,
                message: "An end date later than the start date is required for repeated events!"
            },
            presence: true
        }
    } else {
        if(typeof (collectvalidation) != 'undefined'){
            delete collectvalidation.form_enddate;
        }
    }


    <?php
    if (OEGlobalsBag::getInstance()->getBoolean('select_multi_providers')) {
        ?>
    //If multiple providers is enabled, create provider validation (Note: if no provider is chosen it causes bugs when deleting recurrent events).
    if(typeof (collectvalidation) == 'undefined'){
        collectvalidation = {form_provider:{presence: true}};
    }
    else{
        collectvalidation.form_provider = {presence: true};
    }
        <?php
    }
    ?>

    var submit = submitme(1, event, <?php echo js_escape($form_id); ?>, collectvalidation);
    if(!submit)return $('#form_save').attr('disabled', false);

    $('#form_action').val(value);

    <?php if ($repeats) : ?>
    // existing repeating events need additional prompt
    if ($("#recurr_affect").val() == "") {
        DisableForm();
        // show the current/future/all DIV for the user to choose one
        $("#recurr_popup").css("display", "");
        $('#form_save').attr('disabled', false);
        return false;
    }
    <?php endif; ?>

    SubmitForm();
}

// disable all the form elements outside the recurr_popup
function DisableForm() {
    $("#" + <?php echo js_escape($form_id); ?>).children().attr("disabled", "true");
}

function EnableForm() {
    $("#" + <?php echo js_escape($form_id); ?>).children().removeAttr("disabled");
}

// hide the recurring popup DIV
function HideRecurrPopup() {
    $("#recurr_popup").css("display", "none");
}

function deleteEvent() {
    if (pcVisitListBlockAsksLater(addEditEventConfig.visitListBlock) || confirm(<?php echo xlj('Deleting this event cannot be undone. It cannot be recovered once it is gone. Are you sure you wish to delete this event?'); ?>)) {
        $('#form_action').val("delete");

        <?php if ($repeats) : ?>
        // existing repeating events need additional prompt
        if ($("#recurr_affect").val() == "") {
            DisableForm();
            // show the current/future/all DIV for the user to choose one
            $("#recurr_popup").css("display", "");
            return false;
        }
        <?php endif; ?>

        return SubmitForm();
    }
    return false;
}

function SubmitForm() {
    var f = document.forms[0];
    if (!pcVisitListPastBlockConfirm(addEditEventConfig.visitListPastBlock, f, DateToYYYYMMDD_js(f.form_date.value)) || !pcVisitListBlockConfirm(addEditEventConfig.visitListBlock, f)) return false;
    <?php if (!(OEGlobalsBag::getInstance()->getBoolean('select_multi_providers')) && empty($_GET['prov'])) { // multi providers appt is not supported by check slot avail window, so skip. && is not provider tab. ?>
    if (f.form_action.value != 'delete' && !addEditEventConfig.visitList) {
        // Check slot availability (a Visit List patient has no slot of its own).
        var mins = parseInt(f.form_hour.value) * 60 + parseInt(f.form_minute.value);
        <?php if (OEGlobalsBag::getInstance()->get('time_display_format')  == 1) :
            ?>if (f.form_ampm.value == '2' && mins < 720) mins += 720;<?php endif ?>
        find_available('&cktime=' + mins);
    }
    else {
        top.restoreSession();
        f.submit();
    }
    <?php } else { ?>
        <?php
    /* Support Multi-Provider Events in features */
        $sdate = (string) $date;
        $edate = new DateTime($sdate);
        $edate->modify('tomorrow');
        $edate = $edate->format('Y-m-d');
        $is_holiday = false;
        $holidayService = HolidayService::createForLegacyContext();
        $holidays = $holidayService->getHolidaysByDateRange($sdate, $edate);
        if (in_array($sdate, $holidays, true)) {
            $is_holiday = true;
        }?>
    if (f.form_action.value != 'delete') {
        <?php if ($is_holiday) {?>
        if (!confirm(<?php echo xlj('On this date there is a holiday, use it anyway?'); ?>)) {
            top.restoreSession();
        }
        <?php }?>
    }
    top.restoreSession();
    f.submit();
    <?php } ?>

    return true;
}
</script>
</body>
</html>
