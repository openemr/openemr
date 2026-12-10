<?php

/**
 * Updates the appointment status for a patient with an encounter on a given date. It does
 * nothing unless the feature to auto-update appointment statuses is enabled. This updates the
 * patient tracker board as well as the appointment; see src/Appointment/FlowBoard/FlowBoardChange.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2011, 2016 Rod Roark <rod@sunsetsystems.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

require_once(__DIR__ . '/patient_tracker.inc.php');

function updateAppointmentStatus($pid, $encdate, $newstatus): void
{
    if (empty(OEGlobalsBag::getInstance()->get('gbl_auto_update_appt_status'))) {
        return;
    }

    $query = "SELECT pc_eid, pc_aid, pc_catid, pc_apptstatus, pc_eventDate, pc_startTime, " .
    "pc_hometext, pc_facility, pc_billing_location, pc_room " .
    "FROM openemr_postcalendar_events WHERE " .
    "pc_pid = ? AND pc_recurrtype = 0 AND pc_eventDate = ? " .
    "ORDER BY pc_startTime DESC, pc_eid DESC LIMIT 1";
    $tmp = sqlQuery($query, [\OpenEMR\Services\AppointmentService::calendarPidOrNull($pid), $encdate]);
    if (!empty($tmp['pc_eid'])) {
        $appt_eid = $tmp['pc_eid'];
        $appt_status = $tmp['pc_apptstatus'];
        // Some tests for illogical changes.
        if ($appt_status == '$') {
            return;
        }

        if ($newstatus == '<' && $appt_status == '>') {
            return;
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();

        $encounter = todaysEncounterCheck(
            $pid,
            $tmp['pc_eventDate'],
            $tmp['pc_hometext'],
            $tmp['pc_facility'],
            $tmp['pc_billing_location'],
            $tmp['pc_aid'],
            $tmp['pc_catid'],
            false
        );
        manage_tracker_status(
            $tmp['pc_eventDate'],
            $tmp['pc_startTime'],
            $appt_eid,
            $pid,
            $session->get('authUser'),
            $newstatus,
            $tmp['pc_room'],
            $encounter
        );
    }
}
