<?php

/**
 * LegacyStatusTracker
 *
 * StatusTracker as the Flow Board's status dialog (interface/patient_tracker/
 * patient_tracker_status.php) does it: a check-in status on today's appointment opens the
 * day's encounter when the auto_create_new_encounters setting asks for one and the
 * appointment has none yet, and the status goes into the patient's tracker. The room the
 * appointment has is kept.
 *
 * Needs library/encounter_events.inc.php loaded, for todaysEncounterCheck().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\AppointmentService;
use OpenEMR\Services\PatientTrackerService;
use Psr\Clock\ClockInterface;

final readonly class LegacyStatusTracker implements StatusTracker
{
    /**
     * @param string $userName             the user making the change (users.username), as the tracker records it
     * @param bool   $autoCreateEncounters the auto_create_new_encounters setting
     */
    public function __construct(
        private string $userName,
        private bool $autoCreateEncounters,
        private ClockInterface $clock,
        private PatientTrackerService $tracker = new PatientTrackerService(),
    ) {
    }

    public function track(int $eventId, string $status): void
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `pc_pid`, `pc_eventDate`, `pc_startTime`, `pc_room`, `pc_catid`, `pc_hometext`, `pc_aid`,'
            . ' `pc_facility`, `pc_billing_location` FROM `openemr_postcalendar_events` WHERE `pc_eid` = ?',
            [$eventId]
        );
        if (!is_array($row) || !is_numeric($row['pc_pid'] ?? null) || (int) $row['pc_pid'] <= 0) {
            return;
        }
        $patientId = (int) $row['pc_pid'];
        $date = is_string($row['pc_eventDate'] ?? null) ? $row['pc_eventDate'] : '';
        $time = is_string($row['pc_startTime'] ?? null) ? $row['pc_startTime'] : '';
        $encounter = self::encounter(PatientTrackerService::is_tracker_encounter_exist($date, $time, $patientId, $eventId));
        if (
            $this->autoCreateEncounters
            && $encounter === 0
            && $date === $this->clock->now()->format('Y-m-d')
            && AppointmentService::isCheckInStatus($status)
        ) {
            $encounter = self::encounter(todaysEncounterCheck(
                $patientId,
                $date,
                $row['pc_hometext'] ?? '',
                $row['pc_facility'] ?? '',
                $row['pc_billing_location'] ?? '',
                $row['pc_aid'] ?? '',
                $row['pc_catid'] ?? '',
                false
            ));
        }
        $this->tracker->manage_tracker_status(
            $date,
            $time,
            $eventId,
            $patientId,
            $this->userName,
            $status,
            is_string($row['pc_room'] ?? null) ? $row['pc_room'] : '',
            // 0, as the Flow Board passes it, when there is none.
            (string) $encounter
        );
    }

    /**
     * An encounter number, or 0 for none.
     */
    private static function encounter(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }
}
