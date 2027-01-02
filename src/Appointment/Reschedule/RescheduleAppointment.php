<?php

/**
 * What moving an appointment to another date, or changing a line of it, needs to know about it.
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
use OpenEMR\Appointment\AppointmentReason;

final readonly class RescheduleAppointment
{
    /**
     * @param int  $patientId   0 when it has no patient
     * @param int  $groupId     0 when it is not a group session
     * @param bool $repeats     a repeating appointment (pc_recurrtype other than 0)
     * @param bool $hasCopies   one of several providers' copies, the others still there (pc_multiple)
     * @param bool $onVisitList a Visit List patient (pc_visit_list)
     * @param string $startTime H:i
     * @param int    $duration  seconds
     * @param bool   $allDay    an all-day appointment (no start time to change)
     * @param string $status    the status code (apptstat option_id)
     * @param string $comment   the comment as stored (pc_hometext)
     * @param bool   $isBlock   a Visit List block (the Visit List category), which has no patient
     * @param bool   $seen      checked in or out or in the exam room, now or (unless a later
     *                          status set it back to none, canceled or no show) earlier on its
     *                          date, by its Flow Board history; or with an encounter for its
     *                          patient on its date; for a block, a patient on it
     * @param ?int   $sequence  a Visit List patient's Order # (pc_visit_seq), null when it has none
     * @param ?int   $stop      a Visit List patient's Stop # (pc_visit_stop), null when it has none
     * @param string $followupInterval the follow-up interval (pc_followup_interval), '' when it has none
     * @param bool   $checkedIn a seen single appointment held by a check-in (its status, or its
     *                          Flow Board history), not only by an encounter
     * @param AppointmentReason $reason why the patient is coming (pc_reason, pc_reason_code)
     */
    public function __construct(
        public int $eventId,
        public int $patientId,
        public int $groupId,
        public DateTimeImmutable $date,
        public bool $repeats,
        public bool $hasCopies,
        public bool $onVisitList,
        public string $startTime = '',
        public int $duration = 0,
        public bool $allDay = false,
        public int $providerId = 0,
        public int $facilityId = 0,
        public int $categoryId = 0,
        public string $status = '',
        public string $comment = '',
        public bool $isBlock = false,
        public bool $seen = false,
        public ?int $sequence = null,
        public ?int $stop = null,
        public string $followupInterval = '',
        public bool $checkedIn = false,
        public AppointmentReason $reason = new AppointmentReason(),
    ) {
    }

    /**
     * The appointment as it would be after a move puts it on, or takes it off, a Visit List:
     * what the schedule check is asked about. A Visit List patient has no length of its own.
     *
     * @param int $duration seconds, when it is not on a list
     */
    public function placed(bool $onVisitList, int $duration): self
    {
        return new self(
            eventId: $this->eventId,
            patientId: $this->patientId,
            groupId: $this->groupId,
            date: $this->date,
            repeats: $this->repeats,
            hasCopies: $this->hasCopies,
            onVisitList: $onVisitList,
            startTime: $this->startTime,
            duration: $onVisitList ? 0 : $duration,
            allDay: $this->allDay,
            providerId: $this->providerId,
            facilityId: $this->facilityId,
            categoryId: $this->categoryId,
            status: $this->status,
            comment: $this->comment,
            isBlock: $this->isBlock,
            seen: $this->seen,
            sequence: $onVisitList ? $this->sequence : null,
            stop: $onVisitList ? $this->stop : null,
            followupInterval: $this->followupInterval,
            checkedIn: $this->checkedIn,
            reason: $this->reason,
        );
    }

    /**
     * Why it stays on its date: the patient was seen, or null when nobody was. Held only by an
     * encounter (not $checkedIn), "checked in" would not say why. A block has no status of its
     * own; its patients' are not told apart.
     */
    public function seenRefusal(): ?RescheduleResult
    {
        if (!$this->seen) {
            return null;
        }
        return !$this->isBlock && !$this->checkedIn ? RescheduleResult::HasEncounter : RescheduleResult::Seen;
    }

    /**
     * Whether it is a Visit List block on a date before today. $now is read in the site's time
     * zone, which the calendar's dates are in. Moved to another date or provider, such a block
     * leaves its patients behind, off any list: the user is asked first.
     */
    public function isPastBlock(DateTimeImmutable $now): bool
    {
        return $this->isBlock
            && $this->date->format('Y-m-d') < $now->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
    }

    /**
     * The value a line of the hover box has now, as the box posts it.
     */
    public function current(ChangeField $field): string
    {
        return match ($field) {
            ChangeField::Order => $this->sequence === null ? '' : (string) $this->sequence,
            ChangeField::Stop => $this->stop === null ? '' : (string) $this->stop,
            ChangeField::Time => $this->startTime,
            ChangeField::Provider => (string) $this->providerId,
            ChangeField::Facility => (string) $this->facilityId,
            ChangeField::Category => (string) $this->categoryId,
            ChangeField::Status => $this->status,
            ChangeField::Comment => $this->comment,
            ChangeField::FollowupInterval => $this->followupInterval,
            ChangeField::Reason => $this->reason->text,
        };
    }
}
