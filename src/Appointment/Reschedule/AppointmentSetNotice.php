<?php

/**
 * Tells the rest of OpenEMR that the box changed an appointment, as the appointment dialog does
 * after it saves one: AppointmentSetEvent (appointment.set) with the appointment's ID. Modules
 * listen for it (real-time eligibility, telehealth) instead of watching the calendar table.
 *
 * The dialog's event carries its whole form; this one carries the appointment as it now is,
 * under the calendar table's column names (pc_eid, pc_pid, pc_catid, pc_aid, pc_facility,
 * pc_eventDate, pc_startTime, pc_apptstatus, and pc_confirmation, NULL when not contacted yet).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

use OpenEMR\Events\Appointments\AppointmentSetEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class AppointmentSetNotice
{
    public function __construct(
        private RescheduleStore $store,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * After a change was saved (and committed), so a listener reads it as saved.
     */
    public function announce(int $eventId): void
    {
        $appointment = $this->store->find($eventId);
        if ($appointment === null) {
            return;
        }
        $event = new AppointmentSetEvent([
            'pc_eid' => $appointment->eventId,
            'pc_pid' => $appointment->patientId,
            'pc_catid' => $appointment->categoryId,
            'pc_aid' => $appointment->providerId,
            'pc_facility' => $appointment->facilityId,
            'pc_eventDate' => $appointment->date->format('Y-m-d'),
            'pc_startTime' => $appointment->startTime,
            'pc_apptstatus' => $appointment->status,
            'pc_confirmation' => $appointment->confirmation === '' ? null : $appointment->confirmation,
        ]);
        $event->eid = $appointment->eventId;
        $this->events->dispatch($event, AppointmentSetEvent::EVENT_HANDLE);
    }
}
