<?php

/**
 * RM - allow multiple providers to have been chosen
 *
 *
 * Holds library functions (and hashes) used by the appointment reporting module
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Ian Jardine <https://github.com/epsdky>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2023 Ian Jardine <https://github.com/epsdky>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
*/

require_once(__DIR__ . "/encounter_events.inc.php");
require_once(__DIR__ . "/../interface/main/calendar/modules/PostCalendar/pnincludes/Date/Calc.php");

use OpenEMR\Common\Calendar\DayOfWeek;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Appointments\AppointmentsFilterEvent;
use OpenEMR\Events\BoundFilter;

$COMPARE_FUNCTION_HASH = [
    'doctor' => 'compareAppointmentsByDoctorName',
    'patient' => 'compareAppointmentsByPatientName',
    'pubpid' => 'compareAppointmentsByPatientId',
    'date' => 'compareAppointmentsByDate',
    'time' => 'compareAppointmentsByTime',
    'type' => 'compareAppointmentsByType',
    'comment' => 'compareAppointmentsByComment',
    'status' => 'compareAppointmentsByStatus',
    'completed' => 'compareAppointmentsByCompletedDrugScreen',
    'trackerstatus' => 'compareAppointmentsByTrackerStatus'
];

$ORDERHASH = [
    'doctor' => [ 'doctor', 'date', 'time' ],
    'patient' => [ 'patient', 'date', 'time' ],
    'pubpid' => [ 'pubpid', 'date', 'time' ],
    'date' => [ 'date', 'time', 'type', 'patient' ],
    'time' => [ 'time', 'date', 'patient' ],
    'type' => [ 'type', 'date', 'time', 'patient' ],
    'comment' => [ 'comment', 'date', 'time', 'patient' ],
    'status' => [ 'status', 'date', 'time', 'patient' ],
    'completed' => [ 'completed', 'date', 'time', 'patient' ],
    'trackerstatus' => [ 'trackerstatus', 'date', 'time', 'patient' ],
];

/*Arrays for the interpretation of recurrence patterns.*/
$REPEAT_FREQ = [
    '1' => xl('Every'),
    '2' => xl('Every 2nd'),
    '3' => xl('Every 3rd'),
    '4' => xl('Every 4th'),
    '5' => xl('Every 5th'),
    '6' => xl('Every 6th')
];

$REPEAT_FREQ_TYPE = [
    '0' => xl('day'),
    '1' => xl('week'),
    '2' => xl('month'),
    '3' => xl('year'),
    '4' => xl('workday')
];

$REPEAT_ON_NUM = [
    '1' => xl('1st{{nth}}'),
    '2' => xl('2nd{{nth}}'),
    '3' => xl('3rd{{nth}}'),
    '4' => xl('4th{{nth}}'),
    '5' => xl('Last')
];

$REPEAT_ON_DAY = array_map(
    static fn(DayOfWeek $d): string => $d->label(),
    DayOfWeek::cases(),
);

function checkEvent($recurrtype, $recurrspec): int
{

    $eFlag = 0;

    switch ($recurrtype) {
        case 1:
        case 3:
            if (empty($recurrspec['event_repeat_freq']) || !isset($recurrspec['event_repeat_freq_type'])) {
                $eFlag = 1; }

            break;

        case 2:
            if (empty($recurrspec['event_repeat_on_freq']) || empty($recurrspec['event_repeat_on_num']) || !isset($recurrspec['event_repeat_on_day'])) {
                $eFlag = 1; }

            break;
    }

    return $eFlag;
}

/**
 * Events in the span, including repeats that can be stepped forward.
 */
function fetchEvents($from_date, $to_date, $where_param = null, $orderby_param = null, $tracker_board = false, $nextX = 0, $bind_param = null, $query_param = null): array
{
    $sqlBindArray = [];

    if ($query_param) {
        $query = $query_param;
        if ($bind_param) {
            $sqlBindArray = $bind_param;
        }
    } else {
        //////
        if ($nextX) {
            $where =
            "((e.pc_endDate >= ? AND e.pc_recurrtype > '0') OR " .
            "(e.pc_eventDate >= ?))";

            array_push($sqlBindArray, $from_date, $from_date);
        } else {
          //////
            $where =
            "((e.pc_endDate >= ? AND e.pc_eventDate <= ? AND e.pc_recurrtype > '0') OR " .
            "(e.pc_eventDate >= ? AND e.pc_eventDate <= ?))";

            array_push($sqlBindArray, $from_date, $to_date, $from_date, $to_date);
        }

        if ($where_param) {
            $where .= $where_param;
        }

        // RM add values before more custom conditions are added to the search string
        if ($bind_param) {
            $sqlBindArray = array_merge($sqlBindArray, $bind_param);
        }

        // Filter out appointments based on a custom module filter
        $apptFilterEvent = new AppointmentsFilterEvent(new BoundFilter());
        OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch($apptFilterEvent, AppointmentsFilterEvent::EVENT_HANDLE);
        $boundFilter = $apptFilterEvent->getBoundFilter();
        $sqlBindArray = array_merge($sqlBindArray, $boundFilter->getBoundValues());
        $where .= " AND " . $boundFilter->getFilterClause();

        $order_by = "e.pc_eventDate, e.pc_startTime";
        if ($orderby_param) {
             $order_by = $orderby_param;
        }
        // Tracker Board specific stuff
        $tracker_fields = '';
        $tracker_joins = '';
        if ($tracker_board) {
            $tracker_fields = "e.pc_room, e.pc_pid, t.id, t.date, t.apptdate, t.appttime, t.eid, t.pid, t.original_user, t.encounter, t.lastseq, t.random_drug_test, t.drug_screen_completed, " .
            "q.pt_tracker_id, q.start_datetime, q.room, q.status, q.seq, q.user, " .
            "s.toggle_setting_1, s.toggle_setting_2, s.option_id, ";
            $tracker_joins = "LEFT OUTER JOIN patient_tracker AS t ON t.pid = e.pc_pid AND t.apptdate = e.pc_eventDate AND t.appttime = e.pc_starttime AND t.eid = e.pc_eid " .
            "LEFT OUTER JOIN patient_tracker_element AS q ON q.pt_tracker_id = t.id AND q.seq = t.lastseq " .
            "LEFT OUTER JOIN list_options AS s ON s.list_id = 'apptstat' AND s.option_id = q.status AND s.activity = 1 " ;
        }

        $query = "SELECT " .
        "e.pc_eventDate, e.pc_endDate, e.pc_startTime, e.pc_endTime, e.pc_duration, e.pc_recurrtype, e.pc_recurrspec, e.pc_recurrfreq, e.pc_catid, e.pc_eid, e.pc_gid, " .
        "e.pc_title, e.pc_hometext, e.pc_apptstatus, e.pc_multiple, e.pc_visit_list, " .
        "p.fname, p.mname, p.lname, p.DOB, p.pid, p.pubpid, p.phone_home, p.phone_cell, " .
        "p.street AS address1, p.street_line_2 AS address2," .
        "p.hipaa_allowsms, p.phone_home, p.phone_cell, p.hipaa_voice, p.hipaa_allowemail, p.email, " .
        "u.fname AS ufname, u.mname AS umname, u.lname AS ulname, u.id AS uprovider_id, " .
        "f.name, " .
        "$tracker_fields" .
        "c.pc_catname, c.pc_catid, e.pc_facility " .
        "FROM openemr_postcalendar_events AS e " .
        "$tracker_joins" .
        "LEFT OUTER JOIN facility AS f ON e.pc_facility = f.id " .
        "LEFT OUTER JOIN patient_data AS p ON p.pid = e.pc_pid " .
        "LEFT OUTER JOIN users AS u ON u.id = e.pc_aid " .
        "LEFT OUTER JOIN openemr_postcalendar_categories AS c ON c.pc_catid = e.pc_catid " .
        "WHERE $where " .
        "ORDER BY $order_by";
    }


  ///////////////////////////////////////////////////////////////////////
  // The following code is from the calculateEvents function in the    //
  // PostCalendar Module modified and inserted here by epsdky          //
  ///////////////////////////////////////////////////////////////////////

    $events2 = [];

    $res = sqlStatement($query, $sqlBindArray);

  ////////
    if ($nextX) {
        global $resNotNull;
        $resNotNull = (isset($res) && $res != null);
    }

    while ($event = sqlFetchArray($res)) {
        ///////
        if ($nextX) {
            $stopDate = $event['pc_endDate'];
        } else {
            $stopDate = ($event['pc_endDate'] <= $to_date) ? $event['pc_endDate'] : $to_date;
        }

        ///////
        $incX = 0;

        switch ($event['pc_recurrtype']) {
            case '0':
                $events2[] = $event;

                break;
      //////
            case '1':
            case '3':
                $event_recurrspec = @unserialize($event['pc_recurrspec'], ['allowed_classes' => false]);

                if (checkEvent($event['pc_recurrtype'], $event_recurrspec)) {
                    break; }

                $rfreq = $event_recurrspec['event_repeat_freq'];
                $rtype = $event_recurrspec['event_repeat_freq_type'];
                $exdate = $event_recurrspec['exdate'];

                [$ny, $nm, $nd] = explode('-', (string) $event['pc_eventDate']);
        //        $occurrence = Date_Calc::dateFormat($nd,$nm,$ny,'%Y-%m-%d');
                $occurrence = $event['pc_eventDate'];

                while ($occurrence < $from_date) {
                    $nextOccurrence = \OpenEMR\Common\Calendar\RepeatAdvance::nextDate($nd, $nm, $ny, $rfreq, $rtype, (string) $occurrence);
                    if ($nextOccurrence === null) {
                        $occurrence = null;
                        break;
                    }
                    $occurrence = $nextOccurrence;
                    [$ny, $nm, $nd] = explode('-', $occurrence);
                }

                while ($occurrence !== null && $occurrence <= $stopDate) {
                    $excluded = false;
                    if (isset($exdate)) {
                        foreach (explode(",", (string) $exdate) as $exception) {
                            // occurrence format == yyyy-mm-dd
                            // exception format == yyyymmdd
                            if (preg_replace("/-/", "", (string) $occurrence) == $exception) {
                                $excluded = true;
                            }
                        }
                    }

                    if ($excluded == false) {
                        $event['pc_eventDate'] = $occurrence;
                        $event['pc_endDate'] = null;
                        $events2[] = $event;
                      //////
                        if ($nextX) {
                            ++$incX;
                            if ($incX == $nextX) {
                                break;
                            }
                        }

                      //////
                    }

                    $nextOccurrence = \OpenEMR\Common\Calendar\RepeatAdvance::nextDate($nd, $nm, $ny, $rfreq, $rtype, (string) $occurrence);
                    if ($nextOccurrence === null) {
                        break;
                    }
                    $occurrence = $nextOccurrence;
                    [$ny, $nm, $nd] = explode('-', $occurrence);
                }
                break;

      //////
            case '2':
                $event_recurrspec = @unserialize($event['pc_recurrspec'], ['allowed_classes' => false]);

                if (checkEvent($event['pc_recurrtype'], $event_recurrspec)) {
                    break; }

                $rfreq = $event_recurrspec['event_repeat_on_freq'];
                $rnum  = $event_recurrspec['event_repeat_on_num'];
                $rday  = $event_recurrspec['event_repeat_on_day'];
                $exdate = $event_recurrspec['exdate'];

                [$ny, $nm, $nd] = explode('-', (string) $event['pc_eventDate']);

                if (isset($event_recurrspec['rt2_pf_flag']) && $event_recurrspec['rt2_pf_flag']) {
                    $nd = 1;
                }

                $occuranceYm = "$ny-$nm"; // YYYY-mm
                $from_dateYm = substr((string) $from_date, 0, 7); // YYYY-mm
                $stopDateYm = substr((string) $stopDate, 0, 7); // YYYY-mm

                // $nd will sometimes be 29, 30 or 31 and if used in the mktime functions below
                // a problem with overflow will occur so it is set to 1 to avoid this (for rt2
                // appointments set prior to fix $nd remains unchanged). This can be done since
                // $nd has no influence past the mktime functions.
                while ($occuranceYm < $from_dateYm) {
                    $nextMonth = \OpenEMR\Common\Calendar\RepeatAdvance::nextMonth($ny, $nm, $nd, $rfreq, $occuranceYm);
                    if ($nextMonth === null) {
                        $occuranceYm = null;
                        break;
                    }
                    [$ny, $nm, $nd] = explode('-', $nextMonth);
                    $occuranceYm = "$ny-$nm";
                }

                while ($occuranceYm !== null && $occuranceYm <= $stopDateYm) {
                    // (YYYY-mm)-dd
                    $occurrence = \OpenEMR\Common\Calendar\RepeatAdvance::onDate($rnum, $rday, $nm, $ny);

                    if (is_string($occurrence) && $occurrence >= $from_date && $occurrence <= $stopDate) {
                        $excluded = false;
                        if (isset($exdate)) {
                            foreach (explode(",", (string) $exdate) as $exception) {
                                // occurrence format == yyyy-mm-dd
                                // exception format == yyyymmdd
                                if (preg_replace("/-/", "", $occurrence) == $exception) {
                                    $excluded = true;
                                }
                            }
                        }

                        if ($excluded == false) {
                            $event['pc_eventDate'] = $occurrence;
                            $event['pc_endDate'] = null;
                            $events2[] = $event;
                            //////
                            if ($nextX) {
                                ++$incX;
                                if ($incX == $nextX) {
                                    break;
                                }
                            }

                            //////
                        }
                    }

                    $nextMonth = \OpenEMR\Common\Calendar\RepeatAdvance::nextMonth($ny, $nm, $nd, $rfreq, $occuranceYm);
                    if ($nextMonth === null) {
                        break;
                    }
                    [$ny, $nm, $nd] = explode('-', $nextMonth);
                    $occuranceYm = "$ny-$nm";
                }
                break;
        }
    }

    return $events2;
////////////////////// End of code inserted by epsdky
}

function fetchAllEvents($from_date, $to_date, $provider_id = null, $facility_id = null): array
{
    $sqlBindArray = [];

    $where = "";

    if ($provider_id) {
        $where .= " AND e.pc_aid = ?";
        array_push($sqlBindArray, $provider_id);
    }

    if ($facility_id) {
        $where .= " AND e.pc_facility = ? AND u.facility_id = ?";
        array_push($sqlBindArray, $facility_id, $facility_id);
    }


    $appointments = fetchEvents($from_date, $to_date, $where, null, false, 0, $sqlBindArray);
    return $appointments;
}

//Support for therapy group appointments added by shachar z.
function fetchAppointments($from_date, $to_date, $patient_id = null, $provider_id = null, $facility_id = null, $pc_appstatus = null, $with_out_provider = null, $with_out_facility = null, $pc_catid = null, $tracker_board = false, $nextX = 0, $group_id = null, $patient_name = null): array
{
    $sqlBindArray = [];

    $where = "";

 //RM multiple providers
    if (!empty($provider_id)) {
        // provider_id can be a string or an array
        if (is_array($provider_id)) {
            $quantity = count($provider_id);
            $where .= " AND ( e.pc_aid = ?";
            for ($i = 1; $i < $quantity; $i++) {
                $where .= " OR e.pc_aid = ? ";
            }
            $where .= ")";
            foreach ($provider_id as $x) {
                array_push($sqlBindArray, $x);
            }
        } else {
            $where .= " AND e.pc_aid = ?";
            array_push($sqlBindArray, $provider_id);
        }
    }

    if ($patient_id) {
        // pc_pid is a varchar: compared with text, its index finds the patient's events; compared with a
        // number, every event is read and converted.
        $where .= " AND e.pc_pid = ?";
        array_push($sqlBindArray, \OpenEMR\Services\AppointmentService::calendarPidOrNull($patient_id));
    } elseif ($group_id) {
        //if $group_id this means we want only the group events
        $where .= " AND e.pc_gid = ? AND e.pc_pid = ''";
        array_push($sqlBindArray, $group_id);
    } else {
        $where .= " AND e.pc_pid != ''";
    }

    if ($facility_id) {
        $where .= " AND e.pc_facility = ?";
        array_push($sqlBindArray, $facility_id);
    }

    //Appointment Status Checking
    if ($pc_appstatus != '') {
        $where .= " AND e.pc_apptstatus = ?";
        array_push($sqlBindArray, $pc_appstatus);
    }

    if ($pc_catid != null) {
        $where .= " AND e.pc_catid = ?";
        array_push($sqlBindArray, $pc_catid);
    }

    if ($patient_name != null) {
        $where .= " AND (p.fname LIKE CONCAT('%',?,'%') OR p.lname LIKE CONCAT('%',?,'%'))";
        array_push($sqlBindArray, $patient_name, $patient_name);
    }

    //Without Provider checking
    if ($with_out_provider != '') {
        $where .= " AND e.pc_aid = ''";
    }

    //Without Facility checking
    if ($with_out_facility != '') {
        $where .= " AND e.pc_facility = 0";
    }


    $appointments = fetchEvents($from_date, $to_date, $where, '', $tracker_board, $nextX, $sqlBindArray);
    return $appointments;
}

//Support for therapy group appointments added by shachar z.
function fetchNextXAppts($from_date, $patient_id, $nextX = 1, $group_id = null): array
{

    $appts = [];
    $nextXAppts = [];
    $appts = fetchAppointments($from_date, null, $patient_id, null, null, null, null, null, null, false, $nextX, $group_id);
    if ($appts) {
        $appts = sortAppointments($appts);
        $nextXAppts = array_slice($appts, 0, $nextX);
    }

    return $nextXAppts;
}

function fetchXPastAppts($pid2, $pastApptsNumber, $orderOfAppts = '1'): array
{

    $currentDate = date("Y-m-d");
    $totalAppts = [];
    $res2 = sqlStatement("SELECT MIN(pc_eventDate) as minDate " .
        "FROM openemr_postcalendar_events " .
        "WHERE pc_pid = ? " .
        "AND pc_eventDate < ? ;", [\OpenEMR\Services\AppointmentService::calendarPidOrNull($pid2), $currentDate]);
    $row2 = sqlFetchArray($res2);

    if ($row2['minDate']) {
        $periodOf = '26';
        $limitRight = date("Y-m-d", strtotime("$currentDate -1 day"));
        $limitLeft = date("Y-m-d", strtotime("$limitRight -$periodOf weeks"));
        $apptRangeLeft = $row2['minDate'];
        $count2 = 0;

        while (($limitRight >= $apptRangeLeft) && ($count2 < $pastApptsNumber)) {
            $appts2 = fetchAppointments($limitLeft, $limitRight, $pid2);
            $totalAppts = array_merge($appts2, $totalAppts);
            $limitRight = date("Y-m-d", strtotime("$limitLeft -1 day"));
            $limitLeft = date("Y-m-d", strtotime("$limitRight -$periodOf weeks"));
            $count2 = count($totalAppts);
        }
        if ($orderOfAppts == '1') {
            $eventDate  = array_column($totalAppts, 'pc_eventDate');
            $eventTime  = array_column($totalAppts, 'pc_startTime');
            array_multisort($eventDate, SORT_ASC, $eventTime, SORT_ASC, $totalAppts);
            $totalAppts = array_slice($totalAppts, -$pastApptsNumber, $pastApptsNumber);
        } elseif ($orderOfAppts == '2') {
            $eventDate  = array_column($totalAppts, 'pc_eventDate');
            $eventTime  = array_column($totalAppts, 'pc_startTime');
            array_multisort($eventDate, SORT_DESC, $eventTime, SORT_ASC, $totalAppts);
            $totalAppts = array_slice($totalAppts, 0, $pastApptsNumber);
        }
    }
    return $totalAppts;
}

// get the event slot size in seconds
function getSlotSize()
{
    if (OEGlobalsBag::getInstance()->has('calendar_interval')) {
        return OEGlobalsBag::getInstance()->get('calendar_interval') * 60;
    }

    return 15 * 60;
}

function getAvailableSlots($from_date, $to_date, $provider_id = null, $facility_id = null): array
{
    $appointments = fetchAllEvents($from_date, $to_date, $provider_id, $facility_id);
    $appointments = sortAppointments($appointments, "date");
    $to_datetime = is_string($to_date) ? strtotime($to_date . " 23:59:59") : false;
    $slotSize = getSlotSize();
    if (!is_array($appointments) || $to_datetime === false || !is_int($slotSize) || $slotSize <= 0) {
        return [];
    }

    $availableSlots = [];
    $busyUntil = [];
    for ($i = 0; $i < count($appointments); ++$i) {
        $event = $appointments[$i];
        if (!is_array($event) || $event['pc_catid'] == 3) { // Out of Office
            continue;
        }
        $date = $event['pc_eventDate'];
        $provider_id = $event['uprovider_id'];
        if (!is_string($date) || (!is_int($provider_id) && !is_string($provider_id))) {
            continue;
        }

        if ($event['pc_catid'] == 2) { // In Office
            $start_time = $event['pc_startTime'];
        } else {
            $start_time = $event['pc_endTime'];
            // pc_endTime can wrap to a clock time. Keep the full occupied interval
            // across overlapping visits, bounded by the report to avoid overflow.
            $duration = $event['pc_duration'];
            if (is_numeric($duration) && $duration > 0 && is_string($event['pc_startTime'])) {
                $start = strtotime($date . " " . $event['pc_startTime']);
                if ($start !== false) {
                    $end = $start + min((int) $duration, $to_datetime - $start);
                    $busyUntil[$provider_id] = max($busyUntil[$provider_id] ?? $end, $end);
                }
            }
        }

        // find next appointment with the same provider
        $next_appointment_date = 0;
        $next_appointment_time = 0;
        $appts_count = count($appointments);
        if (
            $appts_count == 1
            && $event['pc_catid'] == '2'
        ) {
            $next_appointment_date = $event['pc_eventDate'];
            $next_appointment_time = $event['pc_endTime'];
        } else {
            for ($j = $i + 1; $j < $appts_count; ++$j) {
                if (is_array($appointments[$j]) && $appointments[$j]['uprovider_id'] == $provider_id) {
                    // if consecutive appointments are in office on separate days...
                    if (
                        $event['pc_catid'] == '2'
                        && $appointments[$j]['pc_catid'] == '2'
                    ) {
                        $next_appointment_date = $event['pc_eventDate'];
                        // default IN OFFICE appt for provider uses a duration of 0
                        // which opens up the entire day after the start time
                        // which prevents the next appointment time from being set
                        // for the $same_day assignment below, so this fix...
                        if ($event['pc_duration'] == 0) {
                            $next_appointment_time = OEGlobalsBag::getInstance()->getInt('schedule_end') . ":00";
                        } else {
                            $next_appointment_time = $event['pc_endTime'];
                        }
                    } else {
                        $next_appointment_date = $appointments[$j]['pc_eventDate'];
                        $next_appointment_time = $appointments[$j]['pc_startTime'];
                    }
                    break;
                }
            }
        }

        if ($next_appointment_date === $date && is_string($next_appointment_time) && $next_appointment_time !== '') {
            $start_datetime = is_string($start_time) ? strtotime($date . " " . $start_time) : false;
            $next_appointment_datetime = strtotime($date . " " . $next_appointment_time);
            $curr_time = max($start_datetime, $busyUntil[$provider_id] ?? $start_datetime);
            if ($curr_time === false || $next_appointment_datetime === false) {
                continue;
            }
            while ($curr_time < $next_appointment_datetime - (getSlotSize() / 2)) {
                //create a new appointment ever 15 minutes
                $time = date("H:i:s", $curr_time);
                $available_slot = createAvailableSlot(
                    $event['pc_eventDate'],
                    $time,
                    $event['ufname'],
                    $event['ulname'],
                    $event['umname']
                );
                $availableSlots [] = $available_slot;
                $curr_time += $slotSize;
            }
        }
    }

    return $availableSlots;
}

function createAvailableSlot($event_date, $start_time, $provider_fname, $provider_lname, $provider_mname = "", $cat_name = "Available"): array
{
    $newSlot = [];
    $newSlot['ulname'] = $provider_lname;
    $newSlot['ufname'] = $provider_fname;
    $newSlot['umname'] = $provider_mname;
    $newSlot['pc_eventDate'] = $event_date;
    $newSlot['pc_startTime'] = $start_time;
    $newSlot['pc_endTime'] = $start_time;
    $newSlot['pc_catname'] = $cat_name;
    return $newSlot;
}

function getCompareFunction($code)
{
    global $COMPARE_FUNCTION_HASH;
    return $COMPARE_FUNCTION_HASH[$code];
}

function getComparisonOrder($code)
{
    global $ORDERHASH;
    return $ORDERHASH[$code];
}


function sortAppointments(array $appointments, $orderBy = 'date')
{
    global $appointment_sort_order;
    $appointment_sort_order = $orderBy;
    usort($appointments, compareAppointments(...));
    return $appointments;
}

// cmp_function for usort
// The comparison function must return an integer less than, equal to,
// or greater than zero if the first argument is considered to be respectively less than, equal to, or greater than the second.
function compareAppointments($appointment1, $appointment2)
{
    global $appointment_sort_order;
    $comparisonOrder = getComparisonOrder($appointment_sort_order);
    foreach ($comparisonOrder as $comparison) {
        $cmp_function = getCompareFunction($comparison);
        $result = $cmp_function($appointment1, $appointment2);
        if (0 != $result) {
            return $result;
        }
    }

    return 0;
}

function compareBasic($e1, $e2): int
{
    if ($e1 < $e2) {
        return -1;
    } elseif ($e1 > $e2) {
        return 1;
    }

    return 0;
}

function compareAppointmentsByDate($appointment1, $appointment2): int
{
    $date1 = strtotime((string) $appointment1['pc_eventDate']);
    $date2 = strtotime((string) $appointment2['pc_eventDate']);

    return compareBasic($date1, $date2);
}

function compareAppointmentsByTime($appointment1, $appointment2): int
{
    $time1 = strtotime((string) $appointment1['pc_startTime']);
    $time2 = strtotime((string) $appointment2['pc_startTime']);

    return compareBasic($time1, $time2);
}

function compareAppointmentsByDoctorName($appointment1, $appointment2): int
{
    $name1 = $appointment1['ulname'];
    $name2 = $appointment2['ulname'];
    $cmp = compareBasic($name1, $name2);
    if ($cmp == 0) {
        $name1 = $appointment1['ufname'];
        $name2 = $appointment2['ufname'];
        return compareBasic($name1, $name2);
    }

    return $cmp;
}

function compareAppointmentsByPatientName($appointment1, $appointment2): int
{
    $name1 = $appointment1['lname'];
    $name2 = $appointment2['lname'];
    $cmp = compareBasic($name1, $name2);
    if ($cmp == 0) {
        $name1 = $appointment1['fname'];
        $name2 = $appointment2['fname'];
        return compareBasic($name1, $name2);
    }

    return $cmp;
}

function compareAppointmentsByType($appointment1, $appointment2): int
{
    $type1 = $appointment1['pc_catid'];
    $type2 = $appointment2['pc_catid'];
    return compareBasic($type1, $type2);
}

function compareAppointmentsByPatientId($appointment1, $appointment2): int
{
    $id1 = $appointment1['pubpid'];
    $id2 = $appointment2['pubpid'];
    return compareBasic($id1, $id2);
}

function compareAppointmentsByComment($appointment1, $appointment2): int
{
    $comment1 = $appointment1['pc_hometext'];
    $comment2 = $appointment2['pc_hometext'];
    return compareBasic($comment1, $comment2);
}

function compareAppointmentsByStatus($appointment1, $appointment2): int
{
    $status1 = $appointment1['pc_apptstatus'];
    $status2 = $appointment2['pc_apptstatus'];
    return compareBasic($status1, $status2);
}

function compareAppointmentsByTrackerStatus($appointment1, $appointment2): int
{
    $trackerstatus1 = $appointment1['status'];
    $trackerstatus2 = $appointment2['status'];
    return compareBasic($trackerstatus1, $trackerstatus2);
}

function compareAppointmentsByCompletedDrugScreen($appointment1, $appointment2): int
{
    $completed1 = $appointment1['drug_screen_completed'];
    $completed2 = $appointment2['drug_screen_completed'];
    return compareBasic($completed1, $completed2);
}

function fetchAppointmentCategories()
{
     $catSQL = " SELECT pc_catid as id, pc_catname as category "
            . " FROM openemr_postcalendar_categories WHERE pc_active=1 and pc_recurrtype=0 and pc_cattype=0";
    if (OEGlobalsBag::getInstance()->getBoolean('enable_group_therapy')) {
        $catSQL .= " OR pc_cattype=3";
    }

    $catSQL .= "  ORDER BY category";
     return sqlStatement($catSQL);
}

function interpretRecurrence($recurr_freq, $recurr_type): string
{
    global $REPEAT_FREQ, $REPEAT_FREQ_TYPE, $REPEAT_ON_NUM, $REPEAT_ON_DAY;
    $interpreted = "";
    $recurr_freq = unserialize($recurr_freq, ['allowed_classes' => false]);
    if ($recurr_type == 1) {
        $interpreted = $REPEAT_FREQ[$recurr_freq['event_repeat_freq']];
        $interpreted .= " " . $REPEAT_FREQ_TYPE[$recurr_freq['event_repeat_freq_type']];
    } elseif ($recurr_type == 2) {
        $interpreted = $REPEAT_FREQ[$recurr_freq['event_repeat_on_freq']];
        $interpreted .= " " . $REPEAT_ON_NUM[$recurr_freq['event_repeat_on_num']];
        $interpreted .= " " . $REPEAT_ON_DAY[$recurr_freq['event_repeat_on_day']];
    } elseif ($recurr_type == 3) {
        $interpreted = $REPEAT_FREQ[1];
        $comma = "";
        $day_arr = explode(",", (string) $recurr_freq['event_repeat_freq']);
        foreach ($day_arr as $day) {
            $interpreted .= $comma . " " . $REPEAT_ON_DAY[$day - 1];
            $comma = ",";
        }
    }

    return $interpreted;
}

function fetchRecurrences($pid): array
{
    $query = "SELECT pe.pc_title, pe.pc_endDate, pe.pc_recurrtype, pe.pc_recurrspec, pc.pc_catname FROM openemr_postcalendar_events AS pe "
                    . "JOIN openemr_postcalendar_categories AS pc ON pe.pc_catid=pc.pc_catid "
                    . "WHERE pe.pc_pid = ?  AND pe.pc_recurrtype > 0;";
    $sqlBindArray = [];
    array_push($sqlBindArray, \OpenEMR\Services\AppointmentService::calendarPidOrNull($pid));
    $res = sqlStatement($query, $sqlBindArray);
    $result_data = [];
    while ($row = sqlFetchArray($res)) {
        $u_recurrspec = unserialize($row['pc_recurrspec'], ['allowed_classes' => false]);
        if (checkEvent($row['pc_recurrtype'], $u_recurrspec)) {
            continue; }
        $row['pc_recurrspec'] = interpretRecurrence($row['pc_recurrspec'], $row['pc_recurrtype']);
        $result_data[] = $row;
    }
    return $result_data;
}

function ends_in_a_week($end_date): bool
{
    $timestamp_in_a_week = strtotime('+7 day');
    $timestamp_end_date = strtotime((string) $end_date);
    if ($timestamp_in_a_week > $timestamp_end_date) {
        return true; //ends in a week
    }

    return false; // ends in more than a week
}

//Checks if recurrence is current (didn't end yet).
function recurrence_is_current($end_date): bool
{
    $end_date_timestamp = strtotime((string) $end_date);
    $current_timestamp = time();
    if ($current_timestamp <= $end_date_timestamp) {
        return true; //recurrence is current
    }

    return false;
}
