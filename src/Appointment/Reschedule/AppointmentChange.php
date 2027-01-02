<?php

/**
 * Changes the start time, provider, facility, category, status, comment or follow-up interval of a patient's
 * appointment, or a Visit List patient's Order # or Stop #, from the calendar's hover box, keeping
 * everything else. Like AppointmentReschedule, only a single,
 * non-repeating appointment of one patient with one provider; and the time of neither a Visit
 * List patient (its list sets it) nor an all-day appointment.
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

final readonly class AppointmentChange
{
    /** The longest comment the box saves, in characters. */
    public const MAX_COMMENT = 1000;

    public function __construct(
        private RescheduleStore $store,
        private ChangeChoices $choices,
        private ScheduleCheck $schedule,
        private AppointmentSetNotice $notice,
        private ClockInterface $clock,
    ) {
    }

    public function options(int $eventId, ChangeField $field): ChangeOptions
    {
        $appointment = $this->store->find($eventId);
        $refusal = self::refusal($appointment, $field);
        if ($refusal !== null || $appointment === null) {
            return ChangeOptions::refused($refusal ?? RescheduleResult::NotFound);
        }
        return ChangeOptions::of($this->choices->options($field, $appointment), $appointment->current($field));
    }

    /**
     * @param string $expect the value the calendar showed
     * @param string $value  the new value: one of options(), or the typed text
     * @param bool   $anyway save a time or provider even when the provider isn't available
     * @param bool   $sure   give a Visit List block on a past date another provider, its
     *                       patients staying with the old one (the user was asked)
     * @param ?int   $patientId the patient the calendar showed it for (0 for a block), or null
     *                          when the caller didn't say; an appointment now for another
     *                          patient is not changed
     * @param ?string $shownDate the date (Y-m-d) the calendar showed it on, or null when the
     *                          caller didn't say; an appointment since moved to another date is
     *                          not changed
     */
    public function change(int $eventId, ChangeField $field, string $expect, string $value, bool $anyway = false, bool $sure = false, ?int $patientId = null, ?string $shownDate = null): RescheduleResult
    {
        $appointment = $this->store->find($eventId);
        $refusal = self::refusal($appointment, $field);
        if ($refusal !== null || $appointment === null) {
            return $refusal ?? RescheduleResult::NotFound;
        }
        if (
            $appointment->current($field) !== $expect
            || ($patientId !== null && $appointment->patientId !== $patientId)
            || ($shownDate !== null && $appointment->date->format('Y-m-d') !== $shownDate)
        ) {
            return RescheduleResult::Changed;
        }
        $maxLength = $field->maxLength();
        if ($maxLength !== null) {
            // Typed text is one line, as the appointment dialog's field is.
            $value = trim(preg_replace('/\s*[\r\n]+\s*/', ' ', $value) ?? $value);
            if (mb_strlen($value) > $maxLength) {
                return RescheduleResult::TooLong;
            }
        }
        if ($value === $expect) {
            return RescheduleResult::Unchanged;
        }
        if ($field->isPicked() && !$this->offered($field, $appointment, $value)) {
            return RescheduleResult::UnknownChoice;
        }
        // A past block's patients are history and stay with its provider, off any list: ask
        // first, as a move to another date does (AppointmentReschedule). Its time alone they follow.
        if (!$sure && $field === ChangeField::Provider && $appointment->isPastBlock($this->clock->now())) {
            return RescheduleResult::PastBlockProvider;
        }
        if (!$anyway && ($field === ChangeField::Time || $field === ChangeField::Provider)) {
            $warning = $this->schedule->warning(
                $appointment,
                $appointment->date,
                $field === ChangeField::Time ? $value : $appointment->startTime,
                $field === ChangeField::Provider ? (int) $value : $appointment->providerId
            );
            if ($warning !== null) {
                return $warning->result();
            }
        }
        $saved = $appointment->isBlock
            ? $this->store->changeBlock($appointment, $field, $expect, $value)
            : $this->store->change($appointment, $field, $expect, $value);
        if (!$saved) {
            return RescheduleResult::Changed;
        }
        $this->notice->announce($eventId);
        return RescheduleResult::Saved;
    }

    private function offered(ChangeField $field, RescheduleAppointment $appointment, string $value): bool
    {
        foreach ($this->choices->options($field, $appointment) as $option) {
            if ($option->value === $value) {
                return true;
            }
        }
        return false;
    }

    private static function refusal(?RescheduleAppointment $appointment, ChangeField $field): ?RescheduleResult
    {
        return match (true) {
            $appointment === null => RescheduleResult::NotFound,
            !$appointment->isBlock && ($appointment->patientId <= 0 || $appointment->groupId > 0) => RescheduleResult::NotAPatientAppointment,
            $appointment->repeats => RescheduleResult::Repeating,
            $appointment->hasCopies => RescheduleResult::MultipleProviders,
            // A block's date, time, provider and facility; its category would make it no block.
            $appointment->isBlock && !in_array($field, [ChangeField::Time, ChangeField::Provider, ChangeField::Facility], true) => RescheduleResult::NotChangeable,
            $field === ChangeField::Time && ($appointment->onVisitList || $appointment->allDay) => RescheduleResult::NotChangeable,
            // Only a Visit List patient has a place and a stop on a list.
            ($field === ChangeField::Order || $field === ChangeField::Stop) && !$appointment->onVisitList => RescheduleResult::NotChangeable,
            default => null,
        };
    }
}
