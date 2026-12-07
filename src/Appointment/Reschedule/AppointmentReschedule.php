<?php

/**
 * AppointmentReschedule
 *
 * Moves a patient's appointment to another date from the calendar's hover box (1 week,
 * 2 weeks, 4 weeks, 2 months, or a date picked), keeping its time, provider, facility and
 * everything else. A Visit List patient joins the list on the new date.
 *
 * Only what the box can move without asking anything: a single, non-repeating appointment of
 * one patient with one provider. Anything else is refused, and the appointment dialog stays
 * the way to change it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

final readonly class AppointmentReschedule
{
    public function __construct(
        private RescheduleStore $store,
        private ScheduleCheck $schedule,
        private AppointmentSetNotice $notice,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param DateTimeImmutable $from the date the calendar showed the appointment on
     * @param DateTimeImmutable $to   the new date
     * @param bool              $anyway move even on a holiday, or when the provider isn't available
     * @param bool              $save   false to only check: Allowed when it would be saved
     * @param bool              $sure   move a Visit List block on a past date, whose patients stay
     *                                  on that date (the user was asked)
     */
    public function move(int $eventId, DateTimeImmutable $from, DateTimeImmutable $to, bool $anyway = false, bool $save = true, bool $sure = false): RescheduleResult
    {
        $appointment = $this->store->find($eventId);
        if ($appointment === null) {
            return RescheduleResult::NotFound;
        }
        if (!$appointment->isBlock && ($appointment->patientId <= 0 || $appointment->groupId > 0)) {
            return RescheduleResult::NotAPatientAppointment;
        }
        if ($appointment->repeats) {
            return RescheduleResult::Repeating;
        }
        if ($appointment->hasCopies) {
            return RescheduleResult::MultipleProviders;
        }
        if ($appointment->date->format('Y-m-d') !== $from->format('Y-m-d')) {
            return RescheduleResult::Changed;
        }
        if ($to->format('Y-m-d') === $from->format('Y-m-d')) {
            return RescheduleResult::Unchanged;
        }
        // A visit already begun belongs to its date; its status, tracking and encounter stay
        // there. A block with such a patient on it stays too, rather than leave the patient behind.
        if ($appointment->seen) {
            return RescheduleResult::Seen;
        }
        // A past block's patients are history and stay on its date, off any list: ask first.
        if ($appointment->isBlock && !$sure && $from->format('Y-m-d') < $this->today()) {
            return RescheduleResult::PastBlockDate;
        }
        $warning = $anyway ? null : $this->schedule->warning($appointment, $to, $appointment->startTime, $appointment->providerId);
        if ($warning !== null) {
            return $warning->result();
        }
        if (!$save) {
            return RescheduleResult::Allowed;
        }

        $moved = match (true) {
            $appointment->isBlock => $this->store->moveBlock($appointment, $to),
            $appointment->onVisitList => $this->store->moveVisitListPatient($appointment, $to),
            default => $this->store->moveDate($appointment, $to),
        };
        if (!$moved) {
            return RescheduleResult::Changed;
        }
        $this->notice->announce($eventId);
        return RescheduleResult::Saved;
    }

    /**
     * Today's date (Y-m-d) in the site's time zone, which the calendar's dates are in.
     */
    private function today(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
    }
}
