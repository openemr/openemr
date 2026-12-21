<?php

/**
 * Holds library functions used by events
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @author    Eldho Chacko <eldho@zhservices.com>
 * @author    Paul Simon K <paul@zhservices.com>
 * @author    Ian Jardine ( github.com/epsdky ) ( Modified calendar_arrived )
 * @copyright Copyright (c) 2010 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . '/patient_tracker.inc.php');

use OpenEMR\Appointment\AppointmentSharing;
use OpenEMR\Appointment\Arrival\ArrivalAppointmentPicker;
use OpenEMR\Appointment\Arrival\ArrivalStatuses;
use OpenEMR\Appointment\RecurringCheckIn;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Encounter\ArrivalEncounterCreator;
use OpenEMR\Services\FormService;

//===============================================================================
// This section handles the events of payment screen.
//===============================================================================
define('REPEAT_EVERY_DAY', 0);
define('REPEAT_EVERY_WEEK', 1);
define('REPEAT_EVERY_MONTH', 2);
define('REPEAT_EVERY_YEAR', 3);
define('REPEAT_EVERY_WORK_DAY', 4);
define('REPEAT_DAYS_EVERY_WEEK', 6);
//===============================================================================
$today = date('Y-m-d');
//===============================================================================
// If unique current date appointment found update status to arrived and create
// encounter
//
function calendar_arrived($form_pid)
{
    // One instant for the day fetched and the time the appointments are ranked against.
    $now = ServiceContainer::getClock()->now();
    $today = $now->format('Y-m-d');
    $appts = fetchAppointments($today, $today, $form_pid);
    $appt_count = count($appts); //
    if ($appt_count == 0) {
        echo "<br /><br /><br /><h2 class='text-center'>" . htmlspecialchars(xl('Sorry No Appointment is Fixed'), ENT_QUOTES) . ". " . htmlspecialchars(xl('No Encounter could be created'), ENT_QUOTES) . ".</h2>";
        exit;
    }
    // With several appointments today, the one the patient is at, or the nearest now.
    $chosen = (new ArrivalAppointmentPicker(ArrivalStatuses::fromDatabase()))->pick($appts, $now);
    if ($chosen === null) {
        echo "<br /><br /><br /><h2 class='text-center'>" . htmlspecialchars(xl('More than one appointment was found'), ENT_QUOTES) . ". " . htmlspecialchars(xl('No Encounter could be created'), ENT_QUOTES) . ".</h2>";
        exit;
    }
    // The appointment's category and provider, as the calendar and the flow board pass them.
    $appt = is_array($appts[$chosen]) ? $appts[$chosen] : [];
    $enc = todaysEncounterCheck($form_pid, '', '', '', '', $appt['uprovider_id'] ?? '', $appt['pc_catid'] ?? '');
    if ($appt['pc_recurrtype'] == 0) {
        sqlStatement("UPDATE openemr_postcalendar_events SET pc_apptstatus = '@' WHERE pc_eid = ?", [$appt['pc_eid']]);
    } else {
        update_event($appt['pc_eid'], $now, is_numeric($form_pid) ? (int) $form_pid : null);
    }
    // No encounter (no patient UUID, or the insert failed): stop before a payment is recorded against 0.
    if (!$enc) {
        echo "<br /><br /><br /><h2 class='text-center'>" . htmlspecialchars(xl('No Encounter could be created'), ENT_QUOTES) . ".</h2>";
        exit;
    }
    return $enc;
}
//
//===============================================================================
// Checks for the patient's encounter ID for today, creating it if there is none.
//
function todaysEncounterCheck($patient_id, $enc_date = '', $reason = '', $fac_id = '', $billing_fac = '', $provider = '', $cat = '', $return_existing = true)
{
    global $today;
    $encounter = todaysEncounterIf($patient_id);
    if ($encounter && (int)OEGlobalsBag::getInstance()->get('auto_create_new_encounters') !== 2) {
        if ($return_existing) {
            return $encounter;
        }

        return 0;
    }

    // Insert it through EncounterService so it gets a UUID and fires the save events.
    return (new ArrivalEncounterCreator())->create($patient_id, $enc_date ?: $today, $reason, $fac_id, $billing_fac, $provider, $cat);
}

    //===============================================================================
    // Checks for the group's encounter ID for today, creating it if there is none.
    //
function todaysTherapyGroupEncounterCheck($group_id, $enc_date = '', $reason = '', $fac_id = '', $billing_fac = '', $provider = '', $cat = '', $return_existing = true, $eid = null)
{
    global $today;
    $encounter = todaysTherapyGroupEncounterIf($group_id);
    if ($encounter) {
        if ($return_existing) {
            return $encounter;
        }

        return 0;
    }

    if (is_array($provider)) {
        $visit_provider = (int)$provider[0];
        $counselors = implode(',', $provider);
    } elseif ($provider) {
        $visit_provider = $counselors = (int)$provider;
    } else {
        $visit_provider = $counselors = null;
    }

    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    $dos = $enc_date ?: $today;
    $visit_reason = $reason ?: xl('Please indicate visit reason');
    $tmprow = sqlQuery("SELECT username, facility, facility_id FROM users WHERE id = ?", [$session->get('authUserID')]);
    $username = $tmprow['username'];
    $facility = $tmprow['facility'];
    $facility_id = $fac_id ? (int)$fac_id : $tmprow['facility_id'];
    $billing_facility = $billing_fac ? (int)$billing_fac : $tmprow['facility_id'];
    $visit_cat = $cat ?: '(NULL)';
    $encounter = QueryUtils::generateId();
    (new FormService())->addForm(
        $encounter,
        "New Therapy Group Encounter",
        sqlInsert(
            "INSERT INTO form_groups_encounter SET " .
            "date = ?, " .
            "reason = ?, " .
            "facility = ?, " .
            "facility_id = ?, " .
            "billing_facility = ?, " .
            "provider_id = ?, " .
            "group_id = ?, " .
            "encounter = ?," .
            "pc_catid = ? ," .
            "appt_id = ? ," .
            "counselors = ? ",
            [$dos,$visit_reason,$facility,$facility_id,$billing_facility,$visit_provider,$group_id,$encounter,$visit_cat, $eid, $counselors]
        ),
        "newGroupEncounter",
        null,
        "1",
        "NOW()",
        $username,
        "",
        $group_id
    );
    return $encounter;
}
//===============================================================================
// Get the patient's encounter ID for today, if it exists.
// In the case of more than one encounter today, pick the last one.
//
function todaysEncounterIf($patient_id)
{
    global $today;
    $tmprow = sqlQuery("SELECT encounter FROM form_encounter WHERE " .
    "pid = ? AND date = ? " .
    "ORDER BY encounter DESC LIMIT 1", [$patient_id,"$today 00:00:00"]);
    return empty($tmprow['encounter']) ? 0 : $tmprow['encounter'];
}
//===============================================================================
// Get the group's encounter ID for today, if it exists.
// In the case of more than one encounter today, pick the last one.
//
function todaysTherapyGroupEncounterIf($group_id)
{
    global $today;
    $tmprow = sqlQuery("SELECT encounter FROM form_groups_encounter WHERE " .
        "group_id = ? AND date = ? " .
        "ORDER BY encounter DESC LIMIT 1", [$group_id,"$today 00:00:00"]);
    return empty($tmprow['encounter']) ? 0 : $tmprow['encounter'];
}
//===============================================================================

// Get the patient's encounter ID for today, creating it if there is none.
//
function todaysEncounter($patient_id, $reason = '')
{
    global $today, $userauthorized;

    if (empty($reason)) {
        $reason = xl('Please indicate visit reason');
    }

  // Was going to use the existing encounter for today if there is one, but
  // decided it's right to always create a new one.  Leaving the code here
  // (and corresponding function above) in case it is ever wanted later.
  /*******************************************************************
  $encounter = todaysEncounterIf($patient_id);
  if ($encounter) return $encounter;
  *******************************************************************/

    $session = SessionWrapperFactory::getInstance()->getActiveSession();
    $authUserID = $session->get('authUserID');
    $tmprow = sqlQuery("SELECT username, facility, facility_id FROM users " .
    "WHERE id = ?", [$authUserID]);
    $username = $tmprow['username'];
    $facility = $tmprow['facility'];
    $facility_id = $tmprow['facility_id'];
    $encounter = QueryUtils::generateId();
    $provider_id = $userauthorized ? $authUserID : 0;
    (new FormService())->addForm(
        $encounter,
        "New Patient Encounter",
        sqlInsert(
            "INSERT INTO form_encounter SET date = ?, onset_date = ?, "  .
            "reason = ?, facility = ?, facility_id = ?, pid = ?, encounter = ?, " .
            "provider_id = ?",
            [$today, $today, $reason, $facility, $facility_id, $patient_id,
            $encounter, $provider_id]
        ),
        "newpatient",
        $patient_id,
        $userauthorized,
        "NOW()",
        $username
    );
    return $encounter;
}
//===============================================================================
// get the original event's repeat specs; $day is the day calendar_arrived() chose the appointment for,
// $patientId the patient checking in (the split is skipped if the series is no longer theirs),
// $attempt how many times the series was found saved meanwhile, $firstRead the series as first read
/** @param array<mixed>|null $firstRead */
function update_event($eid, \DateTimeImmutable $day, ?int $patientId = null, int $attempt = 0, ?array $firstRead = null): void
{
    $origEventRes = sqlStatement("SELECT * FROM openemr_postcalendar_events WHERE pc_eid = ?", [$eid]);
    $origEvent = sqlFetchArray($origEventRes);
    // Not split for the patient checking in when the series is now another patient's.
    // Nor when the day is no longer one of the series' (checked in, or the series changed, since it was chosen).
    // Nor, when tried again, if its schedule changed: the day may no longer be one of its days.
    if ($origEvent === false || ($patientId !== null && (!is_numeric($origEvent['pc_pid']) || (int) $origEvent['pc_pid'] !== $patientId)) || !RecurringCheckIn::hasDay($origEvent, $day) || ($firstRead !== null && !RecurringCheckIn::sameSchedule($firstRead, $origEvent))) {
        return;
    }
    $oldRecurrspec = unserialize($origEvent['pc_recurrspec'], ['allowed_classes' => false]);
    $duration = $origEvent['pc_duration'];
    $starttime = $origEvent['pc_startTime'];
    $endtime = $origEvent['pc_endTime'];
    $selected_date = $day->format("Ymd");
    if ($oldRecurrspec['exdate'] != "") {
        $oldRecurrspec['exdate'] .= "," . $selected_date;
    } else {
        $oldRecurrspec['exdate'] .= $selected_date;
    }

    // specify some special variables needed for the INSERT
  // no recurr specs, this is used for adding a new non-recurring event
        $noRecurrspec = ["event_repeat_freq" => "",
                        "event_repeat_freq_type" => "",
                        "event_repeat_on_num" => "1",
                        "event_repeat_on_day" => "0",
                        "event_repeat_on_freq" => "0",
                        "exdate" => ""
                    ];
    // Useless garbage that we must save.
        $locationspecs = ["event_location" => "",
                            "event_street1" => "",
                            "event_street2" => "",
                            "event_city" => "",
                            "event_state" => "",
                            "event_postal" => ""
                        ];
        $locationspec = serialize($locationspecs);
        $args['event_date'] = $day->format('Y-m-d');
        $args['duration'] = $duration;
    // this event is forced to NOT REPEAT
        $args['form_repeat'] = "0";
        $args['recurrspec'] = $noRecurrspec;
        $args['form_enddate'] = null;
        $args['starttime'] = $starttime;
        $args['endtime'] = $endtime;
        $args['locationspec'] = $locationspec;
        $args['form_category'] = $origEvent['pc_catid'];
        $args['new_multiple_value'] = $origEvent['pc_multiple'];
        $args['form_provider'] = $origEvent['pc_aid'];
        $args['form_pid'] = $origEvent['pc_pid'];
        $args['form_title'] = $origEvent['pc_title'];
        $args['form_allday'] = $origEvent['pc_alldayevent'];
        $args['form_apptstatus'] = '@';
        $args['form_prefcat'] = $origEvent['pc_prefcatid'];
        $args['facility'] = $origEvent['pc_facility'];
        $args['billing_facility'] = $origEvent['pc_billing_location'];
        // The checked-in day is still the same appointment: shared as it is, seen by whom it is, with its text.
        $args['sharing'] = $origEvent['pc_sharing'];
        $args['form_comments'] = $origEvent['pc_hometext'];
        $args['followup_interval'] = $origEvent['pc_followup_interval'];
        // Exclude the day from the series (unless it was saved meanwhile) and add it checked in: both or neither.
        $split = QueryUtils::inTransaction(static function () use ($eid, $origEvent, $oldRecurrspec, $args): bool {
            if (!RecurringCheckIn::excludeDay(is_numeric($eid) ? (int) $eid : 0, $origEvent, serialize($oldRecurrspec))) {
                return false;
            }
            InsertEvent($args, 'payment', is_string($origEvent['pc_informant'] ?? null) ? $origEvent['pc_informant'] : null);
            return true;
        });
    // Saved meanwhile (its comment, say): check the day in from the series as it is now.
    if (!$split && $attempt < 2) {
        update_event($eid, $day, $patientId, $attempt + 1, $firstRead ?? $origEvent);
    }
}
//===============================================================================
// check if event exists
function check_event_exist($eid)
{
    $origEventRes = sqlStatement("SELECT * FROM openemr_postcalendar_events WHERE pc_eid = ?", [$eid]);
    $origEvent = sqlFetchArray($origEventRes);
    $pc_catid = $origEvent['pc_catid'];
    $pc_aid = $origEvent['pc_aid'];
    $pc_pid = $origEvent['pc_pid'];
    $pc_eventDate = date('Y-m-d');
    $pc_startTime = $origEvent['pc_startTime'];
    $pc_endTime = $origEvent['pc_endTime'];
    $pc_facility = $origEvent['pc_facility'];
    $pc_billing_location = $origEvent['pc_billing_location'];
    $pc_recurrspec_array = unserialize($origEvent['pc_recurrspec'], ['allowed_classes' => false]);
    $origEvent = sqlStatement(
        "SELECT * FROM openemr_postcalendar_events WHERE pc_eid != ? and pc_catid=? and pc_aid=? " .
        "and pc_pid=? and pc_eventDate=? and pc_startTime=? and pc_endTime=? and pc_facility=? and pc_billing_location=?",
        [$eid,$pc_catid,$pc_aid,$pc_pid,$pc_eventDate,$pc_startTime,$pc_endTime,$pc_facility,$pc_billing_location]
    );
    if (sqlNumRows($origEvent) > 0) {
        $origEventRow = sqlFetchArray($origEvent);
        return $origEventRow['pc_eid'];
    }
    // True in the delete case, when exdate lists today (dates look like '20110228')
    return str_contains((string) $pc_recurrspec_array['exdate'], date('Ymd'));
}
//===============================================================================
// insert an event
// $args is mainly filled with content from the POST http var
/**
 * @param array<mixed> $args
 * @param ?string      $informant the author (pc_informant): the user making it when null
 */
function InsertEvent($args, $from = 'general', ?string $informant = null): int
{
    $pc_recurrtype = '0';
    if (!empty($args['form_repeat']) || !empty($args['days_every_week'])) {
        if ($args['recurrspec']['event_repeat_freq_type'] == "6") {
            $pc_recurrtype = 3;
        } else {
            $pc_recurrtype = $args['recurrspec']['event_repeat_on_freq'] ? '2' : '1';
        }
    }

    $form_pid = empty($args['form_pid']) ? '' : (\OpenEMR\Services\AppointmentService::calendarPidOrNull($args['form_pid']) ?? '');
    $form_room = empty($args['form_room']) ? '' : $args['form_room'];
    $form_gid = empty($args['form_gid']) ? '' : $args['form_gid'];
    ;
    if ($from == 'general') {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $pc_eid = sqlInsert(
            "INSERT INTO openemr_postcalendar_events ( " .
            "pc_catid, pc_multiple, pc_aid, pc_pid, pc_gid, pc_title, pc_time, pc_hometext, " .
            "pc_informant, pc_eventDate, pc_endDate, pc_duration, pc_recurrtype, " .
            "pc_recurrspec, pc_startTime, pc_endTime, pc_alldayevent, " .
            "pc_apptstatus, pc_prefcatid, pc_location, pc_eventstatus, pc_sharing, pc_facility,pc_billing_location,pc_room,pc_followup_interval " .
            ") VALUES (?,?,?,?,?,?,NOW(),?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,?,?,NULLIF(?, ''))",
            [$args['form_category'],($args['new_multiple_value'] ?? ''),$args['form_provider'],$form_pid,$form_gid,
            $args['form_title'],$args['form_comments'],$informant ?? $session->get('authUserID'),$args['event_date'],
            fixDate(is_string($args['form_enddate']) ? $args['form_enddate'] : null, null),$args['duration'],$pc_recurrtype,serialize($args['recurrspec']),
            $args['starttime'],$args['endtime'],$args['form_allday'],$args['form_apptstatus'],$args['form_prefcat'],
            $args['locationspec'],AppointmentSharing::of($args['sharing'] ?? null),(int)$args['facility'],(int)$args['billing_facility'],$form_room,$args['followup_interval'] ?? null]
        );

            // Manage tracker status.
        if (!empty($form_pid)) {
            manage_tracker_status($args['event_date'], $args['starttime'], $pc_eid, $form_pid, $session->get('authUser'), $args['form_apptstatus'], $args['form_room']);
        }

            OEGlobalsBag::getInstance()->set('temporary-eid-for-manage-tracker', $pc_eid); // used by manage tracker module to set correct encounter in tracker when check in

            return $pc_eid;
    } elseif ($from == 'payment') {
        return QueryUtils::sqlInsert(
            "INSERT INTO openemr_postcalendar_events ( " .
            "pc_catid, pc_multiple, pc_aid, pc_pid, pc_title, pc_time, " .
            "pc_eventDate, pc_endDate, pc_duration, pc_recurrtype, " .
            "pc_recurrspec, pc_startTime, pc_endTime, pc_alldayevent, " .
            "pc_apptstatus, pc_prefcatid, pc_location, pc_eventstatus, pc_sharing, pc_facility,pc_billing_location,pc_hometext,pc_followup_interval,pc_informant " .
            ") VALUES (?,?,?,?,?,NOW(),?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [$args['form_category'],$args['new_multiple_value'],$args['form_provider'],$form_pid,$args['form_title'],
                $args['event_date'],fixDate(is_string($args['form_enddate']) ? $args['form_enddate'] : null, null),$args['duration'],$pc_recurrtype,serialize($args['recurrspec']),
                $args['starttime'],$args['endtime'],$args['form_allday'],$args['form_apptstatus'],$args['form_prefcat'], $args['locationspec'],
            1,
            AppointmentSharing::of($args['sharing'] ?? null),
            (int)$args['facility'],
            (int)$args['billing_facility'],
            $args['form_comments'],
            $args['followup_interval'],
            $informant]
        );
    }
    throw new \InvalidArgumentException('InsertEvent() inserts a general or a payment appointment');
}
//================================================================================================================
/**
 * __increment()
 * returns the next valid date for an event based on the
 * current day,month,year,freq and type
 *
 * @private
 * @returns string YYYY-MM-DD
 */
function &__increment($d, $m, $y, $f, $t)
{
    if ($t == REPEAT_DAYS_EVERY_WEEK) {
        $old_appointment_date = date('Y-m-d', mktime(0, 0, 0, $m, $d, $y));
        $next_appointment_date = getTheNextAppointment($old_appointment_date, $f);
        return $next_appointment_date;
    }

    if ($t == REPEAT_EVERY_DAY) {
        $d += $f;
    } elseif ($t == REPEAT_EVERY_WORK_DAY) {
        // a workday is defined as Mon,Tue,Wed,Thu,Fri
        // repeating on every or Nth work day means to not include
        // weekends (Sat/Sun) in the increment... tricky

        // ugh, a day-by-day loop seems necessary here, something where
        // we can check to see if the day is a Sat/Sun and increment
        // the frequency count so as to ignore the weekend. hmmmm....
        $orig_freq = $f;
        for ($daycount = 1; $daycount <= $orig_freq; $daycount++) {
            $nextWorkDOW = date('w', mktime(0, 0, 0, $m, ($d + $daycount), $y));
            if (is_weekend_day($nextWorkDOW)) {
                $f++;
            }
        }

        // and finally make sure we haven't landed on a end week days
        // adjust as necessary
        $nextWorkDOW = date('w', mktime(0, 0, 0, $m, ($d + $f), $y));
        if (count(OEGlobalsBag::getInstance()->get('weekend_days')) === 2) {
            if ($nextWorkDOW == OEGlobalsBag::getInstance()->get('weekend_days')[0]) {
                $f += 2;
            } elseif ($nextWorkDOW == OEGlobalsBag::getInstance()->get('weekend_days')[1]) {
                $f++;
            }
        } elseif (count(OEGlobalsBag::getInstance()->get('weekend_days')) === 1 && $nextWorkDOW === OEGlobalsBag::getInstance()->get('weekend_days')[0]) {
            $f++;
        }

        $d += $f;
    } elseif ($t == REPEAT_EVERY_WEEK) {
        $d += 7 * $f;
    } elseif ($t == REPEAT_EVERY_MONTH) {
        $m += $f;
    } elseif ($t == REPEAT_EVERY_YEAR) {
        $y += $f;
    }

    $dtYMD = date('Y-m-d', mktime(0, 0, 0, $m, $d, $y));
    return $dtYMD;
}

function getTheNextAppointment($appointment_date, $freq)
{
    $day_arr = explode(",", (string) $freq);
    $date_arr = [];
    foreach ($day_arr as $day) {
        $day = getDayName($day);
        $date = date('Y-m-d', strtotime("next " . $day, strtotime((string) $appointment_date)));
        $date_arr[] = $date;
    }
    return getEarliestDate($date_arr);
}

function getDayName($day_num)
{
    if ($day_num == "1") {
        return "sunday";
    }

    if ($day_num == "2") {
        return "monday";
    }

    if ($day_num == "3") {
        return "tuesday";
    }

    if ($day_num == "4") {
        return "wednesday";
    }

    if ($day_num == "5") {
        return "thursday";
    }

    if ($day_num == "6") {
        return "friday";
    }

    if ($day_num == "7") {
        return "saturday";
    }
}


function getEarliestDate($date_arr)
{
    $earliest = ($date_arr[0]);
    foreach ($date_arr as $date) {
        if (strtotime((string) $date) < strtotime((string) $earliest)) {
            $earliest = $date;
        }
    }

    return $earliest;
}
//================================================================================================================
