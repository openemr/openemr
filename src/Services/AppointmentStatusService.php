<?php

/**
 * AppointmentStatusService: moves a patient's appointment on an encounter date to a new status
 * through the patient tracker (moved here from library/appointment_status.inc.php).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @copyright Copyright (c) 2011, 2016 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2026 Marcello Costagliola <marcello.costagliola1@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Encounter\ArrivalEncounterCreator;

class AppointmentStatusService extends BaseService
{
    public const TABLE_NAME = 'openemr_postcalendar_events';

    /**
     * Binds the service to the calendar events table; the update itself is static.
     */
    public function __construct()
    {
        parent::__construct(self::TABLE_NAME);
    }

    /**
     * Moves the patient's latest non-recurring appointment on $encdate to $newstatus, through the
     * patient tracker, when the gbl_auto_update_appt_status switch is on. A '$' appointment is
     * never changed, and a '>' one is not moved back to '<'. The patient tracker board changes with
     * the appointment; see src/Appointment/FlowBoard/FlowBoardChange.php.
     *
     * Moved from library/appointment_status.inc.php (updateAppointmentStatus).
     */
    public static function updateAppointmentStatus(int|string $pid, string $encdate, string $newstatus): void
    {
        // The values empty() treats as empty, as the legacy check did. The switch has no entry in
        // library/globals.inc.php, so a site that uses it writes the globals row by hand.
        $autoUpdate = OEGlobalsBag::getInstance()->get('gbl_auto_update_appt_status');
        if (in_array($autoUpdate, [null, false, 0, 0.0, '', '0', []], true)) {
            return;
        }

        $appointment = QueryUtils::querySingleRow(
            "SELECT pc_eid, pc_aid, pc_catid, pc_apptstatus, pc_eventDate, pc_startTime, " .
            "pc_hometext, pc_facility, pc_billing_location, pc_room " .
            "FROM openemr_postcalendar_events WHERE " .
            "pc_pid = ? AND pc_recurrtype = 0 AND pc_eventDate = ? " .
            "ORDER BY pc_startTime DESC, pc_eid DESC LIMIT 1",
            [AppointmentService::calendarPidOrNull($pid), $encdate]
        );
        // pc_eid is the auto-increment key, so every row found has a non-empty one.
        if ($appointment === false) {
            return;
        }

        // Some tests for illogical changes.
        $currentStatus = $appointment['pc_apptstatus'];
        if ($currentStatus === '$') {
            return;
        }
        if ($newstatus === '<' && $currentStatus === '>') {
            return;
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();

        $encounter = self::openEncounter($pid, $appointment);
        (new PatientTrackerService())->manage_tracker_status(
            $appointment['pc_eventDate'],
            $appointment['pc_startTime'],
            $appointment['pc_eid'],
            $pid,
            $session->get('authUser'),
            $newstatus,
            is_string($appointment['pc_room']) ? $appointment['pc_room'] : '',
            (string) $encounter
        );
    }

    /**
     * Opens the visit of an appointment and returns its number, or 0 when none is opened. A patient
     * who already has a visit today gets another one only when auto_create_new_encounters is 2.
     *
     * The same rule as todaysEncounterCheck() with $return_existing off. That function is in
     * library/encounter_events.inc.php, which must be loaded from the global scope: its queries use
     * the global $today that the file sets. A service cannot count on that.
     *
     * @param array<mixed> $appointment the openemr_postcalendar_events row
     */
    private static function openEncounter(int|string $pid, array $appointment): int
    {
        $todaysEncounter = QueryUtils::fetchSingleValue(
            "SELECT encounter FROM form_encounter WHERE pid = ? AND date = ? ORDER BY encounter DESC LIMIT 1",
            'encounter',
            [$pid, date('Y-m-d') . ' 00:00:00']
        );
        $hasEncounter = !in_array($todaysEncounter, [null, 0, '0'], true);
        // Cast as todaysEncounterCheck() does: getInt() reads '02' as an invalid number and gives 0.
        if ($hasEncounter && (int) OEGlobalsBag::getInstance()->getString('auto_create_new_encounters') !== 2) {
            return 0;
        }

        return (new ArrivalEncounterCreator())->create(
            $pid,
            $appointment['pc_eventDate'],
            $appointment['pc_hometext'],
            $appointment['pc_facility'],
            $appointment['pc_billing_location'],
            $appointment['pc_aid'],
            $appointment['pc_catid']
        );
    }
}
