<?php

/**
 * AppointmentChange
 *
 * Changes the start time, provider, facility or category of a patient's appointment from the
 * calendar's hover box, keeping everything else. Like AppointmentReschedule, only a single,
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

final readonly class AppointmentChange
{
    public function __construct(
        private RescheduleStore $store,
        private ChangeChoices $choices,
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
     * @param string $value  the new value, one of options()
     */
    public function change(int $eventId, ChangeField $field, string $expect, string $value): RescheduleResult
    {
        $appointment = $this->store->find($eventId);
        $refusal = self::refusal($appointment, $field);
        if ($refusal !== null || $appointment === null) {
            return $refusal ?? RescheduleResult::NotFound;
        }
        if ($appointment->current($field) !== $expect) {
            return RescheduleResult::Changed;
        }
        if ($value === $expect) {
            return RescheduleResult::Unchanged;
        }
        $offered = false;
        foreach ($this->choices->options($field, $appointment) as $option) {
            $offered = $offered || $option->value === $value;
        }
        if (!$offered) {
            return RescheduleResult::UnknownChoice;
        }
        return $this->store->change($eventId, $field, $expect, $value, $appointment->onVisitList)
            ? RescheduleResult::Saved
            : RescheduleResult::Changed;
    }

    private static function refusal(?RescheduleAppointment $appointment, ChangeField $field): ?RescheduleResult
    {
        return match (true) {
            $appointment === null => RescheduleResult::NotFound,
            $appointment->patientId <= 0, $appointment->groupId > 0 => RescheduleResult::NotAPatientAppointment,
            $appointment->repeats => RescheduleResult::Repeating,
            $appointment->hasCopies => RescheduleResult::MultipleProviders,
            $field === ChangeField::Time && ($appointment->onVisitList || $appointment->allDay) => RescheduleResult::NotChangeable,
            default => null,
        };
    }
}
