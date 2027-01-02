<?php

/**
 * RescheduleStore on openemr_postcalendar_events, with Visit List patients placed by
 * VisitListService the way the appointment dialog places them, and a new status recorded for
 * the Flow Board by StatusTracker.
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
use LogicException;
use OpenEMR\Appointment\AppointmentReason;
use OpenEMR\Appointment\AppointmentReasonList;
use OpenEMR\Appointment\FlowBoard\TrackerTime;
use OpenEMR\Appointment\VisitList\VisitListBlockSave;
use OpenEMR\Appointment\VisitList\VisitListCopies;
use OpenEMR\Appointment\VisitList\VisitListRepeatScope;
use OpenEMR\Appointment\VisitList\VisitListService;
use OpenEMR\Common\Database\QueryUtils;

final readonly class LegacyRescheduleStore implements RescheduleStore
{
    /**
     * Joined to the appointment `e`, the other providers' copies that share its pc_multiple:
     * an UPDATE with `NO_COPIES` in its WHERE changes an appointment only while it has none, so
     * a provider added since it was read stops the change. (MySQL refuses a subquery on the
     * table an UPDATE changes, so this is a join.)
     */
    private const COPIES = ' LEFT JOIN `openemr_postcalendar_events` `c` ON `e`.`pc_multiple` > 0'
        . ' AND `c`.`pc_multiple` = `e`.`pc_multiple` AND `c`.`pc_eid` <> `e`.`pc_eid`';
    private const NO_COPIES = ' AND `c`.`pc_eid` IS NULL';

    /**
     * The status `o` (list_options, list apptstat) means the patient came: it checks in or out,
     * or is In exam room, which has no setting for it, so it is the code OpenEMR ships with.
     */
    private const CAME = "`o`.`list_id` = 'apptstat' AND (`o`.`toggle_setting_1` = 1 OR `o`.`toggle_setting_2` = 1 OR `o`.`option_id` = '<')";
    /** The appointment `e` has such a status. */
    private const STATUS_SEEN = 'EXISTS (SELECT 1 FROM `list_options` `o` WHERE `o`.`option_id` = `e`.`pc_apptstatus` AND ' . self::CAME . ')';
    /**
     * No status, or canceled, canceled under 24 hours or no show (ArrivalStatuses::NOT_SEEN):
     * the patient is not there, so a check-in before it was taken back or set by mistake.
     */
    private const RESET = "('-', '', 'x', '%', '?')";
    /** The appointment `e` has such a status. */
    private const STATUS_RESET = '`e`.`pc_apptstatus` IN ' . self::RESET;
    /**
     * An encounter for the patient of the appointment `e` on its date, however it was made: New
     * Encounter writes none to the Flow Board row.
     */
    private const ENCOUNTER = "EXISTS (SELECT 1 FROM `form_encounter` `fe` WHERE `fe`.`pid` = CAST(NULLIF(`e`.`pc_pid`, '') AS SIGNED)"
        . ' AND `fe`.`pid` > 0 AND `fe`.`date` >= `e`.`pc_eventDate` AND `fe`.`date` < `e`.`pc_eventDate` + INTERVAL 1 DAY)';
    /**
     * The history of the Flow Board row `t` has a status that means the patient came, with no
     * RESET status after it (seq is stored as text).
     */
    private const CAME_SINCE_RESET = 'EXISTS (SELECT 1 FROM `patient_tracker_element` `h`'
        . ' INNER JOIN `list_options` `o` ON `o`.`option_id` = `h`.`status` WHERE `h`.`pt_tracker_id` = `t`.`id` AND ' . self::CAME
        . ' AND `h`.`status` NOT IN ' . self::RESET . ' AND NOT EXISTS (SELECT 1 FROM `patient_tracker_element` `r`'
        . ' WHERE `r`.`pt_tracker_id` = `t`.`id` AND `r`.`status` IN ' . self::RESET
        . ' AND CAST(`r`.`seq` AS UNSIGNED) > CAST(`h`.`seq` AS UNSIGNED)))';
    /** The Flow Board row `t` is the appointment `e`'s, for its date. */
    private const TRACKER_ROW = 'SELECT 1 FROM `patient_tracker` `t` WHERE `t`.`eid` = `e`.`pc_eid` AND `t`.`apptdate` = `e`.`pc_eventDate`';
    /**
     * The appointment `e` was checked in on its date: it has such a status, or its Flow Board
     * row's history checked the patient in after the last RESET status and the appointment has
     * none now (a later status, such as Coding done, may not check anyone in).
     */
    private const CHECKED_IN = self::STATUS_SEEN
        . ' OR EXISTS (' . self::TRACKER_ROW . ' AND NOT (' . self::STATUS_RESET . ') AND ' . self::CAME_SINCE_RESET . ')';
    /** The patient of the appointment `e` has an encounter on its date, or its Flow Board row has one. */
    private const HAS_ENCOUNTER = self::ENCOUNTER . ' OR EXISTS (' . self::TRACKER_ROW . ' AND `t`.`encounter` > 0)';
    /**
     * Whether the appointment `e` has been seen on its date: checked in, or with an encounter.
     * A Flow Board row alone says nothing: saving the appointment dialog adds one to any
     * appointment, whatever its status.
     */
    private const SEEN = '(' . self::CHECKED_IN . ') OR (' . self::HAS_ENCOUNTER . ')';

    /**
     * The appointment `e` still has the date, start time, length, provider and category it was
     * found with: what the schedule check and the rules were answered for. Bound by checked().
     */
    private const CHECKED = " AND `e`.`pc_eventDate` = ? AND COALESCE(LEFT(`e`.`pc_startTime`, 5), '') = ?"
        . ' AND COALESCE(`e`.`pc_duration`, 0) = ? AND `e`.`pc_aid` = ? AND `e`.`pc_catid` = ?';

    /**
     * The appointment is still for the patient it was read with, so a line changed for one
     * patient never lands on another's. No patient is stored as '', NULL or 0.
     */
    private const SAME_PATIENT = "CAST(COALESCE(NULLIF(`e`.`pc_pid`, ''), '0') AS SIGNED) = ?";

    /** The status of an appointment with none (apptstat), which a moved appointment starts with. */
    private const NO_STATUS = '-';

    /**
     * @param string $informant the user making the change, recorded as the dialog records it (pc_informant)
     */
    public function __construct(
        private string $informant,
        private StatusTracker $statusTracker,
        private VisitListService $visitLists,
        private TrackerTime $trackerTime = new TrackerTime(),
    ) {
    }

    public function find(int $eventId): ?RescheduleAppointment
    {
        // Copies of a several-provider appointment share its pc_multiple; count the ones that
        // are still there rather than trusting the number, which outlives deleted copies.
        $row = QueryUtils::querySingleRow(
            'SELECT `e`.`pc_pid`, `e`.`pc_gid`, `e`.`pc_eventDate`, `e`.`pc_recurrtype`, `e`.`pc_visit_list`,'
            . ' `e`.`pc_startTime`, `e`.`pc_duration`, `e`.`pc_alldayevent`, `e`.`pc_aid`, `e`.`pc_facility`, `e`.`pc_catid`,'
            . ' `e`.`pc_apptstatus`, `e`.`pc_hometext`, `e`.`pc_followup_interval`, `e`.`pc_reason`, `e`.`pc_reason_code`, `e`.`pc_visit_seq`, `e`.`pc_visit_stop`,'
            . ' (' . self::SEEN . ') AS `seen`, (' . self::CHECKED_IN . ') AS `checked_in`,'
            . ' (SELECT COUNT(*) FROM `openemr_postcalendar_events` `c`'
            . ' WHERE `e`.`pc_multiple` > 0 AND `c`.`pc_multiple` = `e`.`pc_multiple` AND `c`.`pc_eid` <> `e`.`pc_eid`) AS `copies`'
            . ' FROM `openemr_postcalendar_events` `e` WHERE `e`.`pc_eid` = ?',
            [$eventId]
        );
        if (!is_array($row)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', self::text($row['pc_eventDate'] ?? null));
        if ($date === false) {
            return null;
        }
        $isBlock = self::number($row['pc_catid'] ?? null) === $this->visitLists->categoryId();
        // A block is seen when a patient on it is: moving it would take that visit along.
        $seen = $isBlock
            ? $this->patientsSeen($this->visitLists->blockSave($eventId, VisitListRepeatScope::AllDates, $date->format('Y-m-d')))
            : self::number($row['seen'] ?? null) === 1;
        return new RescheduleAppointment(
            eventId: $eventId,
            patientId: self::number($row['pc_pid'] ?? null),
            groupId: self::number($row['pc_gid'] ?? null),
            date: $date,
            repeats: self::number($row['pc_recurrtype'] ?? null) !== 0,
            hasCopies: self::number($row['copies'] ?? null) > 0,
            onVisitList: self::number($row['pc_visit_list'] ?? null) === 1,
            startTime: substr(self::text($row['pc_startTime'] ?? null), 0, 5),
            duration: self::number($row['pc_duration'] ?? null),
            allDay: self::number($row['pc_alldayevent'] ?? null) === 1,
            providerId: self::number($row['pc_aid'] ?? null),
            facilityId: self::number($row['pc_facility'] ?? null),
            categoryId: self::number($row['pc_catid'] ?? null),
            status: self::text($row['pc_apptstatus'] ?? null),
            comment: self::text($row['pc_hometext'] ?? null),
            isBlock: $isBlock,
            seen: $seen,
            // Why a single appointment is held, which a block's patients are not told apart by.
            checkedIn: !$isBlock && self::number($row['checked_in'] ?? null) === 1,
            sequence: self::number($row['pc_visit_seq'] ?? null) > 0 ? self::number($row['pc_visit_seq'] ?? null) : null,
            stop: self::number($row['pc_visit_stop'] ?? null) > 0 ? self::number($row['pc_visit_stop'] ?? null) : null,
            followupInterval: self::text($row['pc_followup_interval'] ?? null),
            reason: new AppointmentReason(self::text($row['pc_reason'] ?? null), self::text($row['pc_reason_code'] ?? null)),
        );
    }

    public function moveDate(RescheduleAppointment $appointment, DateTimeImmutable $to): bool
    {
        return $this->write($appointment, $to, false);
    }

    public function moveVisitListPatient(RescheduleAppointment $appointment, DateTimeImmutable $to): bool
    {
        $eventId = $appointment->eventId;
        $from = $appointment->date;
        return QueryUtils::inTransaction(function () use ($appointment, $eventId, $from, $to): bool {
            // The lists it leaves and joins first, in lockLists() order, as every save that
            // renumbers a list holds them; holding the row before them could deadlock with one.
            $this->visitLists->lockLists([
                [$appointment->providerId, $from->format('Y-m-d')],
                [$appointment->providerId, $to->format('Y-m-d')],
            ]);
            // Hold the row so its Stop # and list place cannot change before it is placed again.
            $row = QueryUtils::querySingleRow(
                'SELECT `pc_visit_stop`, `pc_aid`, `pc_startTime` FROM `openemr_postcalendar_events`'
                . ' WHERE `pc_eid` = ? AND `pc_eventDate` = ? AND `pc_recurrtype` = 0 AND `pc_visit_list` = 1'
                . ' FOR UPDATE',
                [$eventId, $from->format('Y-m-d')]
            );
            if (!is_array($row)) {
                return false;
            }
            $stop = self::number($row['pc_visit_stop'] ?? null);
            // On the new date it starts with the block that covers its time, not at the time its
            // old block began; with no such block place() finds one, or keeps the time.
            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $to->format('Y-m-d') . ' ' . self::text($row['pc_startTime'] ?? null));
            // claimingBlockStart() gives none for a row with no provider: it keeps its time.
            $blockStart = $start === false ? null : $this->visitLists->claimingBlockStart(self::number($row['pc_aid'] ?? null), $start);
            $before = $this->visitLists->copiesBefore($eventId);
            if (!$this->write($appointment, $to, true, $blockStart?->format('H:i:s'))) {
                return false;
            }
            $this->visitLists->place($eventId, null, $stop > 0 ? $stop : null, $before);
            return true;
        });
    }

    public function change(RescheduleAppointment $appointment, ChangeField $field, string $expect, string $value): bool
    {
        $eventId = $appointment->eventId;
        $onVisitList = $appointment->onVisitList;
        if ($field === ChangeField::Order) {
            $place = filter_var($value, FILTER_VALIDATE_INT);
            $shown = self::numberOrNone($expect);
            if (!is_int($place) || $place < 1 || $shown < 0) {
                return false;
            }
            // Another place on the same list: the date, time and provider stay. The Order # the
            // box showed is 0 for none yet.
            return $this->place(
                $appointment,
                new CalendarSlot($appointment->date, $appointment->startTime, $appointment->providerId),
                $place,
                $shown
            );
        }
        if ($field === ChangeField::Status) {
            // One transaction, joined by the tracker's own writes: the row stays locked until the
            // status is tracked (no other save can slip in between), and a failure in tracking
            // undoes the status too.
            return QueryUtils::inOuterTransaction(function () use ($appointment, $eventId, $expect, $value): bool {
                if (!$this->writeField($appointment, ChangeField::Status, $expect, $value)) {
                    return false;
                }
                $this->statusTracker->track($eventId, $value);
                return true;
            });
        }
        if ($field === ChangeField::Time) {
            return QueryUtils::inTransaction(function () use ($appointment, $expect, $value): bool {
                if (!$this->writeField($appointment, ChangeField::Time, $expect, $value)) {
                    return false;
                }
                $this->moveTracking($appointment, $value);
                return true;
            });
        }
        if ($field !== ChangeField::Provider || !$onVisitList) {
            return $this->writeField($appointment, $field, $expect, $value);
        }
        // A Visit List patient seen by another provider joins that provider's list that day.
        return QueryUtils::inTransaction(function () use ($appointment, $eventId, $expect, $value): bool {
            // The lists it leaves and joins first, in lockLists() order, as every save that
            // renumbers a list holds them; holding the row before them could deadlock with one.
            $date = $appointment->date->format('Y-m-d');
            $lists = [[$appointment->providerId, $date]];
            $newProviderId = filter_var($value, FILTER_VALIDATE_INT);
            if (is_int($newProviderId)) {
                $lists[] = [$newProviderId, $date];
            }
            $this->visitLists->lockLists($lists);
            $row = QueryUtils::querySingleRow(
                'SELECT `pc_visit_stop` FROM `openemr_postcalendar_events`'
                . ' WHERE `pc_eid` = ? AND `pc_aid` = ? AND `pc_recurrtype` = 0 AND `pc_visit_list` = 1'
                . ' FOR UPDATE',
                [$eventId, $expect]
            );
            if (!is_array($row)) {
                return false;
            }
            $stop = self::number($row['pc_visit_stop'] ?? null);
            $before = $this->visitLists->copiesBefore($eventId);
            if (!$this->writeField($appointment, ChangeField::Provider, $expect, $value)) {
                return false;
            }
            $this->visitLists->place($eventId, null, $stop > 0 ? $stop : null, $before);
            return true;
        });
    }

    public function moveBlock(RescheduleAppointment $appointment, DateTimeImmutable $to): bool
    {
        return $this->withPatients(
            $appointment,
            fn (): bool => $this->write($appointment, $to, false),
            true,
            [[$appointment->providerId, $to->format('Y-m-d')]]
        );
    }

    public function changeBlock(RescheduleAppointment $appointment, ChangeField $field, string $expect, string $value): bool
    {
        $write = fn (): bool => $this->writeField($appointment, $field, $expect, $value);
        if ($field !== ChangeField::Time && $field !== ChangeField::Provider) {
            // The patients keep their facility, as they do when the dialog changes the block's.
            return $write();
        }
        $newProviderId = filter_var($value, FILTER_VALIDATE_INT);
        $lands = $field === ChangeField::Provider && is_int($newProviderId)
            ? [[$newProviderId, $appointment->date->format('Y-m-d')]]
            : [];
        return $this->withPatients($appointment, $write, false, $lands);
    }

    public function moveTimed(RescheduleAppointment $appointment, CalendarSlot $to): bool
    {
        return QueryUtils::inTransaction(fn (): bool => $this->writeSlot($appointment, $to, $appointment->duration));
    }

    public function placeOnList(RescheduleAppointment $appointment, CalendarSlot $to, int $position): bool
    {
        return $this->place($appointment, $to, $position, null);
    }

    /**
     * placeOnList(), and only while the patient still has Order # $expectSequence when given:
     * 0 for a patient with no Order # yet.
     */
    private function place(RescheduleAppointment $appointment, CalendarSlot $to, int $position, ?int $expectSequence): bool
    {
        return QueryUtils::inTransaction(function () use ($appointment, $to, $position, $expectSequence): bool {
            $eventId = $appointment->eventId;
            // The lists it leaves and joins first, in lockLists() order, as every save that
            // renumbers a list holds them; holding the row before them could deadlock with one.
            $this->visitLists->lockLists([
                [$appointment->providerId, $appointment->date->format('Y-m-d')],
                [$to->providerId, $to->date->format('Y-m-d')],
            ]);
            // Hold the row, while it is as it was found, so its Stop # and list place cannot
            // change before it is placed again.
            $row = QueryUtils::querySingleRow(
                'SELECT `e`.`pc_visit_stop` FROM `openemr_postcalendar_events` `e`' . self::COPIES
                . ' WHERE `e`.`pc_eid` = ? AND `e`.`pc_recurrtype` = 0 AND `e`.`pc_alldayevent` = 0 AND `e`.`pc_visit_list` = ?'
                . ($expectSequence === null ? '' : ' AND COALESCE(`e`.`pc_visit_seq`, 0) = ?')
                . self::NO_COPIES . self::CHECKED . ' FOR UPDATE',
                [
                    $eventId, $appointment->onVisitList ? 1 : 0,
                    ...($expectSequence === null ? [] : [$expectSequence]),
                    ...self::checked($appointment),
                ]
            );
            if (!is_array($row)) {
                return false;
            }
            $stop = $appointment->onVisitList ? self::number($row['pc_visit_stop'] ?? null) : 0;
            $before = $this->visitLists->copiesBefore($eventId);
            $sameSlot = $appointment->onVisitList && $to->sameDate($appointment->date)
                && $to->providerId === $appointment->providerId && $to->time === $appointment->startTime;
            if ($sameSlot) {
                // Another place on the same list: only the Order # changes. An UPDATE that
                // writes the row as it is would change no rows, so record the change alone.
                QueryUtils::sqlStatementThrowException(
                    'UPDATE `openemr_postcalendar_events` SET `pc_time` = NOW(), `pc_informant` = ? WHERE `pc_eid` = ?',
                    [$this->informant, $eventId]
                );
            } elseif (!$this->writeSlot($appointment, $to, $appointment->duration)) {
                // At the block's start, and with its length until place() clears it.
                return false;
            }
            // The lists it left, to close their gaps; not the start it had, which place()
            // would put back on the same date and provider, off the block it was dropped on.
            // Last is null to place(): LAST_PLACE is no Order # to write.
            $this->visitLists->place(
                $eventId,
                $position === self::LAST_PLACE ? null : $position,
                $stop > 0 ? $stop : null,
                new VisitListCopies($before->multiple, [], $before->lists)
            );
            return true;
        });
    }

    public function takeOffList(RescheduleAppointment $appointment, CalendarSlot $to, int $duration): bool
    {
        return QueryUtils::inTransaction(function () use ($appointment, $to, $duration): bool {
            // The list it leaves first, as every save that renumbers a list holds them.
            $this->visitLists->lockLists([[$appointment->providerId, $appointment->date->format('Y-m-d')]]);
            QueryUtils::querySingleRow('SELECT `pc_eid` FROM `openemr_postcalendar_events` WHERE `pc_eid` = ? FOR UPDATE', [$appointment->eventId]);
            $before = $this->visitLists->copiesBefore($appointment->eventId);
            if (!$this->writeSlot($appointment, $to, $duration, true)) {
                return false;
            }
            $this->visitLists->closeGaps($before);
            return true;
        });
    }

    public function moveBlockTo(RescheduleAppointment $appointment, CalendarSlot $to): bool
    {
        return $this->withPatients(
            $appointment,
            fn (): bool => $this->writeSlot($appointment, $to, $appointment->duration),
            !$to->sameDate($appointment->date),
            [[$to->providerId, $to->date->format('Y-m-d')]]
        );
    }

    public function listStart(int $providerId, DateTimeImmutable $start): ?string
    {
        return $this->visitLists->claimingBlockStart($providerId, $start)?->format('H:i');
    }

    public function defaultDuration(int $categoryId): int
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `pc_duration` FROM `openemr_postcalendar_categories` WHERE `pc_catid` = ?',
            [$categoryId]
        );
        return is_array($row) ? max(0, self::number($row['pc_duration'] ?? null)) : 0;
    }

    /**
     * Write a new date, start time and provider (and length) only while the appointment is as
     * it was found (CHECKED), still single and non-repeating, with no other providers' copies,
     * not all-day, still on (or off) a Visit List as it was found, and, for another date, not
     * seen on its date. Another date starts it again with no status, as moveDate() does; on the
     * same date its Flow Board tracking goes with it. Call it inside a transaction.
     *
     * @param int  $duration  seconds
     * @param bool $leaveList take it off its Visit List (no Order # or Stop #)
     */
    private function writeSlot(RescheduleAppointment $appointment, CalendarSlot $to, int $duration, bool $leaveList = false): bool
    {
        $fromDate = $appointment->date->format('Y-m-d');
        $toDate = $to->date->format('Y-m-d');
        $newDate = $fromDate !== $toDate;
        $start = $to->time . ':00';
        // A multiple-table UPDATE sets its columns in no set order, so nothing here reads a
        // column another assignment changes.
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openemr_postcalendar_events` `e`' . self::COPIES . ' SET `e`.`pc_eventDate` = ?,'
            . ' `e`.`pc_endDate` = CASE WHEN `e`.`pc_endDate` = ? THEN ? ELSE `e`.`pc_endDate` END,'
            . ' `e`.`pc_startTime` = ?, `e`.`pc_endTime` = ADDTIME(?, SEC_TO_TIME(?)), `e`.`pc_duration` = ?, `e`.`pc_aid` = ?,'
            . ' `e`.`pc_apptstatus` = COALESCE(?, `e`.`pc_apptstatus`),'
            . ' `e`.`pc_visit_list` = ?, `e`.`pc_visit_seq` = IF(?, NULL, `e`.`pc_visit_seq`), `e`.`pc_visit_stop` = IF(?, NULL, `e`.`pc_visit_stop`),'
            . ' `e`.`pc_time` = NOW(), `e`.`pc_informant` = ?'
            . ' WHERE `e`.`pc_eid` = ? AND `e`.`pc_recurrtype` = 0 AND `e`.`pc_alldayevent` = 0 AND `e`.`pc_visit_list` = ?'
            . self::NO_COPIES . self::CHECKED . ($newDate ? ' AND NOT (' . self::SEEN . ')' : ''),
            [
                $toDate, $fromDate, $toDate,
                $start, $start, $duration, $duration, $to->providerId,
                $newDate ? self::NO_STATUS : null,
                $appointment->onVisitList && !$leaveList ? 1 : 0, $leaveList ? 1 : 0, $leaveList ? 1 : 0,
                $this->informant,
                $appointment->eventId, $appointment->onVisitList ? 1 : 0,
                ...self::checked($appointment),
            ]
        );
        if (QueryUtils::affectedRows() !== 1) {
            return false;
        }
        if (!$newDate) {
            $this->moveTracking($appointment, $to->time);
        }
        return true;
    }

    /**
     * Its Flow Board tracking goes with an appointment given another start on its date.
     *
     * @param string $time its start now (H:i)
     */
    private function moveTracking(RescheduleAppointment $appointment, string $time): void
    {
        if ($appointment->startTime === '' || $time === '') {
            return;
        }
        $this->trackerTime->move(
            $appointment->eventId,
            $appointment->date->format('Y-m-d'),
            $appointment->startTime . ':00',
            $time . ':00'
        );
    }

    /**
     * Write a change to a Visit List block and move its patients after it, in one transaction
     * with the block's row locked first, so no other save of the block slips in between.
     * Before that row, the lists it leaves and lands on, with their blocks held for update
     * (lockLists()): two saves of different blocks on one provider's day then take their
     * blocks in one order, rather than each holding its own and waiting for the other's.
     * Those are all locking reads, so the patients blockSave() reads are the ones there after
     * the waits, a patient placed while it waited included.
     *
     * @param callable(): bool          $write   the block's own change; false when nothing changed
     * @param bool                      $newDate a move to another date, which a seen patient stops
     * @param list<array{int, string}>  $lands   provider ID and date (Y-m-d) of the lists it moves to
     */
    private function withPatients(RescheduleAppointment $appointment, callable $write, bool $newDate, array $lands = []): bool
    {
        $eventId = $appointment->eventId;
        return QueryUtils::inTransaction(function () use ($eventId, $appointment, $write, $newDate, $lands): bool {
            $this->visitLists->lockLists([[$appointment->providerId, $appointment->date->format('Y-m-d')], ...$lands], true);
            QueryUtils::querySingleRow('SELECT `pc_eid` FROM `openemr_postcalendar_events` WHERE `pc_eid` = ? FOR UPDATE', [$eventId]);
            // A single block: every date is its one date.
            $before = $this->visitLists->blockSave($eventId, VisitListRepeatScope::AllDates, $appointment->date->format('Y-m-d'));
            // Seen since the box loaded: the visit stays on its date, and so does the block.
            if ($newDate && $this->patientsSeenLocked($before)) {
                return false;
            }
            if (!$write()) {
                return false;
            }
            if ($before !== null) {
                $this->visitLists->moveWithBlock($before, null);
            }
            return true;
        });
    }

    /**
     * Whether a patient on the block (its lists before a save) has been seen on their date.
     */
    private function patientsSeen(?VisitListBlockSave $before): bool
    {
        $eventIds = self::patientEventIds($before);
        if ($eventIds === []) {
            return false;
        }
        $row = QueryUtils::querySingleRow(
            'SELECT 1 AS `seen` FROM `openemr_postcalendar_events` `e` WHERE `e`.`pc_eid` IN ('
            . self::placeholders($eventIds) . ') AND (' . self::SEEN . ') LIMIT 1',
            $eventIds
        );
        return is_array($row);
    }

    /**
     * As patientsSeen(), inside a block move's transaction, with locking reads: they see what is
     * committed now rather than the transaction's first snapshot, and they hold the patients'
     * appointments, their patients' encounters on those dates, their tracker rows (the `eid`
     * index range) and those rows' history, so a check-in or an encounter can't change or add to
     * them until the move commits or rolls back.
     */
    private function patientsSeenLocked(?VisitListBlockSave $before): bool
    {
        $eventIds = self::patientEventIds($before);
        if ($eventIds === []) {
            return false;
        }
        $dates = [];
        $statusReset = [];
        // The patient ID and date (Y-m-d) of each appointment.
        $encounterDays = [];
        foreach (
            QueryUtils::fetchRecords(
                // The patient as ENCOUNTER reads pc_pid, so both checks match the same encounters.
                "SELECT `e`.`pc_eid`, CAST(NULLIF(`e`.`pc_pid`, '') AS SIGNED) AS `patient_id`, `e`.`pc_eventDate`,"
                . ' (' . self::STATUS_SEEN . ') AS `status_seen`,'
                . ' (' . self::STATUS_RESET . ') AS `status_reset`'
                . ' FROM `openemr_postcalendar_events` `e` WHERE `e`.`pc_eid` IN (' . self::placeholders($eventIds) . ') FOR UPDATE',
                $eventIds
            ) as $row
        ) {
            if (in_array($row['status_seen'] ?? null, [1, '1'], true)) {
                return true;
            }
            $eventId = $row['pc_eid'] ?? null;
            $date = $row['pc_eventDate'] ?? null;
            if (is_numeric($eventId) && is_string($date)) {
                $dates[(int) $eventId] = $date;
                $statusReset[(int) $eventId] = self::number($row['status_reset'] ?? null) === 1;
                $patientId = self::number($row['patient_id'] ?? null);
                if ($patientId > 0) {
                    $encounterDays[] = [$patientId, $date];
                }
            }
        }
        foreach ($encounterDays as [$patientId, $date]) {
            $encounter = QueryUtils::fetchRecords(
                'SELECT 1 AS `seen` FROM `form_encounter` WHERE `pid` = ? AND `date` >= ? AND `date` < DATE_ADD(?, INTERVAL 1 DAY) LIMIT 1 LOCK IN SHARE MODE',
                [$patientId, $date, $date]
            );
            if ($encounter !== []) {
                return true;
            }
        }
        $trackerIds = [];
        foreach (
            QueryUtils::fetchRecords(
                'SELECT `id`, `eid`, `apptdate`, `encounter` FROM `patient_tracker` WHERE `eid` IN (' . self::placeholders($eventIds) . ') LOCK IN SHARE MODE',
                $eventIds
            ) as $row
        ) {
            $eventId = $row['eid'] ?? null;
            if (!is_numeric($eventId) || ($dates[(int) $eventId] ?? null) !== ($row['apptdate'] ?? null)) {
                continue;
            }
            if (self::number($row['encounter'] ?? null) > 0) {
                return true;
            }
            if (!($statusReset[(int) $eventId] ?? false)) {
                $trackerIds[] = self::number($row['id'] ?? null);
            }
        }
        if ($trackerIds === []) {
            return false;
        }
        // As CAME_SINCE_RESET: each row's history in order, a RESET status undoing a check-in.
        // At one seq a RESET status comes first, since CAME_SINCE_RESET needs one strictly later.
        $came = [];
        foreach (
            QueryUtils::fetchRecords(
                'SELECT `h`.`pt_tracker_id`, (`h`.`status` IN ' . self::RESET . ') AS `reset`, (`o`.`option_id` IS NOT NULL) AS `came`'
                . ' FROM `patient_tracker_element` `h` LEFT JOIN `list_options` `o` ON `o`.`option_id` = `h`.`status` AND ' . self::CAME
                . ' WHERE `h`.`pt_tracker_id` IN (' . implode(',', array_fill(0, count($trackerIds), '?')) . ')'
                . ' ORDER BY `h`.`pt_tracker_id`, CAST(`h`.`seq` AS UNSIGNED), (`h`.`status` IN ' . self::RESET . ') DESC LOCK IN SHARE MODE',
                $trackerIds
            ) as $row
        ) {
            $trackerId = self::number($row['pt_tracker_id'] ?? null);
            if (self::number($row['reset'] ?? null) === 1) {
                $came[$trackerId] = false;
            } elseif (self::number($row['came'] ?? null) === 1) {
                $came[$trackerId] = true;
            }
        }
        return in_array(true, $came, true);
    }

    /**
     * @return list<int>
     */
    private static function patientEventIds(?VisitListBlockSave $before): array
    {
        $eventIds = [];
        foreach ($before->lists ?? [] as $list) {
            foreach ($list->entries as $entry) {
                $eventIds[] = $entry->eventId;
            }
        }
        return $eventIds;
    }

    /**
     * @param non-empty-list<int> $values
     */
    private static function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    /**
     * The values CHECKED is bound to: the appointment as it was found.
     *
     * @return list<int|string>
     */
    private static function checked(RescheduleAppointment $appointment): array
    {
        return [
            $appointment->date->format('Y-m-d'),
            $appointment->startTime,
            $appointment->duration,
            $appointment->providerId,
            $appointment->categoryId,
        ];
    }

    /**
     * An Order # or Stop # as the box last showed it, '' for none: the number, 0 for none
     * (stored as NULL or 0). Anything else is -1, which no stored number matches.
     */
    private static function numberOrNone(string $shown): int
    {
        if ($shown === '') {
            return 0;
        }
        $number = filter_var($shown, FILTER_VALIDATE_INT);
        return is_int($number) ? $number : -1;
    }

    /**
     * Change one line only while it still has $expect, the appointment is as it was found
     * (CHECKED), and it is still single, non-repeating, with no other providers' copies, and on
     * (or off) a Visit List as it was found.
     */
    private function writeField(RescheduleAppointment $appointment, ChangeField $field, string $expect, string $value): bool
    {
        [$set, $setBinds, $where, $whereBinds] = match ($field) {
            // No Stop # is stored as NULL; the other patients keep theirs.
            ChangeField::Stop => ['`e`.`pc_visit_stop` = ?', [$value === '' ? null : $value], 'COALESCE(`e`.`pc_visit_stop`, 0) = ?', [self::numberOrNone($expect)]],
            ChangeField::Time => [
                '`e`.`pc_startTime` = ?, `e`.`pc_endTime` = ADDTIME(?, SEC_TO_TIME(`e`.`pc_duration`))',
                [$value . ':00', $value . ':00'],
                '`e`.`pc_startTime` = ? AND `e`.`pc_alldayevent` = 0',
                [$expect . ':00'],
            ],
            ChangeField::Provider => ['`e`.`pc_aid` = ?', [$value], '`e`.`pc_aid` = ?', [$expect]],
            ChangeField::Facility => ['`e`.`pc_facility` = ?', [$value], '`e`.`pc_facility` = ?', [$expect]],
            // A title that was the category's name follows it, as the appointment dialog does.
            ChangeField::Category => [
                '`e`.`pc_title` = CASE WHEN `e`.`pc_title` = (SELECT `k`.`pc_catname` FROM `openemr_postcalendar_categories` `k` WHERE `k`.`pc_catid` = ?)'
                . ' THEN (SELECT `k`.`pc_catname` FROM `openemr_postcalendar_categories` `k` WHERE `k`.`pc_catid` = ?) ELSE `e`.`pc_title` END,'
                . ' `e`.`pc_catid` = ?',
                [$expect, $value, $value],
                '`e`.`pc_catid` = ?',
                [$expect],
            ],
            ChangeField::Status => ['`e`.`pc_apptstatus` = ?', [$value], '`e`.`pc_apptstatus` = ?', [$expect]],
            // Byte for byte: the column's collation would take a comment differing only in case
            // or trailing spaces for the one the box showed.
            ChangeField::Comment => ['`e`.`pc_hometext` = ?', [$value], "BINARY COALESCE(`e`.`pc_hometext`, '') = BINARY ?", [$expect]],
            // None is stored as NULL.
            ChangeField::FollowupInterval => [
                '`e`.`pc_followup_interval` = ?',
                [$value === '' ? null : $value],
                "BINARY COALESCE(`e`.`pc_followup_interval`, '') = BINARY ?",
                [$expect],
            ],
            // Each reason's code is saved with it.
            ChangeField::Reason => [
                "`e`.`pc_reason` = NULLIF(?, ''), `e`.`pc_reason_code` = NULLIF(?, '')",
                [$value, AppointmentReason::fromText($value, $appointment->reason, AppointmentReasonList::codes())->codes],
                "BINARY COALESCE(`e`.`pc_reason`, '') = BINARY ?",
                [$expect],
            ],
            // A place on a list renumbers the others: change() places it.
            ChangeField::Order => throw new LogicException('An Order # is placed, not written'),
        };
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openemr_postcalendar_events` `e`' . self::COPIES
            . ' SET ' . $set . ', `e`.`pc_time` = NOW(), `e`.`pc_informant` = ?'
            . ' WHERE `e`.`pc_eid` = ? AND `e`.`pc_recurrtype` = 0 AND `e`.`pc_visit_list` = ?' . self::NO_COPIES
            . self::CHECKED . ' AND ' . self::SAME_PATIENT . ' AND ' . $where,
            [
                ...$setBinds, $this->informant, $appointment->eventId, $appointment->onVisitList ? 1 : 0, ...self::checked($appointment),
                $appointment->patientId, ...$whereBinds,
            ]
        );
        return QueryUtils::affectedRows() === 1;
    }

    /**
     * Move the date of the appointment only while it is as it was found (CHECKED), still single
     * and non-repeating, with no other providers' copies, not seen on its date, and still on (or
     * off) a Visit List as $onVisitList says. $startTime (H:i:s), when given, becomes its start
     * and end (a Visit List patient has no length). Its status described its old date: it starts
     * again with none.
     */
    private function write(RescheduleAppointment $appointment, DateTimeImmutable $to, bool $onVisitList, ?string $startTime = null): bool
    {
        $fromDate = $appointment->date->format('Y-m-d');
        $toDate = $to->format('Y-m-d');
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openemr_postcalendar_events` `e`' . self::COPIES . ' SET `e`.`pc_eventDate` = ?,'
            . ' `e`.`pc_endDate` = CASE WHEN `e`.`pc_endDate` = ? THEN ? ELSE `e`.`pc_endDate` END,'
            . ' `e`.`pc_startTime` = COALESCE(?, `e`.`pc_startTime`), `e`.`pc_endTime` = COALESCE(?, `e`.`pc_endTime`),'
            . ' `e`.`pc_apptstatus` = ?, `e`.`pc_time` = NOW(), `e`.`pc_informant` = ?'
            . ' WHERE `e`.`pc_eid` = ? AND `e`.`pc_recurrtype` = 0 AND `e`.`pc_visit_list` = ?'
            . self::NO_COPIES . self::CHECKED . ' AND NOT (' . self::SEEN . ')',
            [$toDate, $fromDate, $toDate, $startTime, $startTime, self::NO_STATUS, $this->informant, $appointment->eventId, $onVisitList ? 1 : 0, ...self::checked($appointment)]
        );
        return QueryUtils::affectedRows() === 1;
    }

    private static function number(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        return is_string($value) && preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
