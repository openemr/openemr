<?php

/**
 * AppointmentMove
 *
 * Moves an appointment dragged on the calendar's day or week grid: to another time, day or
 * provider, onto a Visit List or to another place on one, or off a list onto the grid. The
 * date, time and provider change together, as one save.
 *
 * As the hover box, only what can be moved without asking anything: a single, non-repeating
 * appointment of one patient with one provider, or a single Visit List block (its patients go
 * with it). Anything else is refused, and the appointment dialog stays the way to change it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

use Psr\Clock\ClockInterface;

final readonly class AppointmentMove
{
    /** How long an appointment taken off a Visit List is when its category gives no length. */
    private const FALLBACK_DURATION = 900;

    public function __construct(
        private RescheduleStore $store,
        private ScheduleCheck $schedule,
        private AppointmentSetNotice $notice,
        private ChangeChoices $choices,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param CalendarSlot $from     where the calendar showed it: the date it was shown on, its
     *                               time ('' for a Visit List patient or an all-day one) and
     *                               provider, and the length it showed when sent
     * @param CalendarSlot $to       where it was dropped; for a place on a Visit List, the
     *                               time is the block's start; the length a Visit List patient
     *                               gets on the grid when sent
     * @param ?int         $position the Order # it gets on the Visit List it was dropped on
     *                               (RescheduleStore::LAST_PLACE: last); null when dropped
     *                               on the grid
     * @param bool         $anyway   move even on a holiday, or when the provider isn't available
     * @param bool         $save     false to only check: Allowed when it would be saved
     * @param bool         $sure     move a Visit List block on a past date to another date or
     *                               provider, its patients staying where they are (the user
     *                               was asked)
     */
    public function move(int $eventId, CalendarSlot $from, CalendarSlot $to, ?int $position, bool $anyway = false, bool $save = true, bool $sure = false): RescheduleResult
    {
        $appointment = $this->store->find($eventId);
        $refusal = $this->refusal($appointment, $from, $to, $position);
        if ($refusal !== null || $appointment === null) {
            return $refusal ?? RescheduleResult::NotFound;
        }

        // Only a provider the hover box offers, whatever the schedule says (see AppointmentChange).
        if ($to->providerId !== $appointment->providerId && !$this->offersProvider($appointment, $to->providerId)) {
            return RescheduleResult::UnknownChoice;
        }

        // A past block's patients are history and stay where they are, off any list: ask first,
        // as the hover box does. A new time alone they follow.
        if (!$sure && $appointment->isPastBlock($this->clock->now())) {
            if (!$to->sameDate($appointment->date)) {
                return RescheduleResult::PastBlockDate;
            }
            if ($to->providerId !== $appointment->providerId) {
                return RescheduleResult::PastBlockProvider;
            }
        }

        $toList = $position !== null;
        $duration = $appointment->duration;
        if ($appointment->onVisitList && !$toList) {
            // The length it is given (an Undo giving back what it had), or its category's.
            $duration = $to->duration ?? $this->store->defaultDuration($appointment->categoryId);
            $duration = $duration > 0 ? $duration : self::FALLBACK_DURATION;
        }
        // An end that can't be stored would be saved wrong. A patient on a list has no length.
        if (!$toList && !$to->endFits($duration)) {
            return RescheduleResult::NotChangeable;
        }
        if ($toList && $this->store->listStart($to->providerId, $to->start()) !== $to->time) {
            return RescheduleResult::NoList;
        }
        if (!$anyway) {
            $warning = $this->schedule->warning(
                $appointment->isBlock ? $appointment : $appointment->placed($toList, $duration),
                $to->date,
                $to->time,
                $to->providerId
            );
            if ($warning !== null) {
                return $warning->result();
            }
        }
        if (!$save) {
            return RescheduleResult::Allowed;
        }

        $moved = match (true) {
            $appointment->isBlock => $this->store->moveBlockTo($appointment, $to),
            $position !== null => $this->store->placeOnList($appointment, $to, $position),
            $appointment->onVisitList => $this->store->takeOffList($appointment, $to, $duration),
            default => $this->store->moveTimed($appointment, $to),
        };
        if (!$moved) {
            return RescheduleResult::Changed;
        }
        $this->notice->announce($eventId);
        return RescheduleResult::Saved;
    }

    private function offersProvider(RescheduleAppointment $appointment, int $providerId): bool
    {
        foreach ($this->choices->options(ChangeField::Provider, $appointment) as $option) {
            if ($option->value === (string) $providerId) {
                return true;
            }
        }
        return false;
    }

    private function refusal(?RescheduleAppointment $appointment, CalendarSlot $from, CalendarSlot $to, ?int $position): ?RescheduleResult
    {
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
        // Where the calendar showed it: a Visit List patient's or an all-day appointment's
        // time is not its own, so the calendar shows none.
        $shownTime = $appointment->onVisitList || $appointment->allDay ? '' : $appointment->startTime;
        // The length too, when the calendar sent it: its Undo gives that length back.
        if (
            !$from->sameDate($appointment->date) || $from->time !== $shownTime || $from->providerId !== $appointment->providerId
            || ($from->duration !== null && $from->duration !== $appointment->duration)
        ) {
            return RescheduleResult::Changed;
        }
        // An all-day appointment has no time to drop on; a block holds a list, and isn't on one;
        // a drop always has a time.
        if ($appointment->allDay || $to->time === '' || ($appointment->isBlock && $position !== null)) {
            return RescheduleResult::NotChangeable;
        }
        $sameSlot = $to->sameDate($appointment->date) && $to->providerId === $appointment->providerId
            && $to->time === $appointment->startTime;
        // A Visit List patient dropped on the grid leaves its list, even at its block's start.
        if ($sameSlot && ($appointment->onVisitList ? $position !== null && $position === $appointment->sequence : $position === null)) {
            return RescheduleResult::Unchanged;
        }
        // A visit already begun belongs to its date (see AppointmentReschedule).
        if ($appointment->seen && !$to->sameDate($appointment->date)) {
            return RescheduleResult::Seen;
        }
        return null;
    }
}
