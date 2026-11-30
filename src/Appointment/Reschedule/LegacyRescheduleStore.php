<?php

/**
 * LegacyRescheduleStore
 *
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
     * Whether the appointment `e` has been seen on its date: a Flow Board row for it (which an
     * encounter made from the board hangs on), or a check-in or check-out status.
     */
    private const SEEN = 'EXISTS (SELECT 1 FROM `patient_tracker` `t` WHERE `t`.`eid` = `e`.`pc_eid` AND `t`.`apptdate` = `e`.`pc_eventDate`)'
        . " OR EXISTS (SELECT 1 FROM `list_options` `o` WHERE `o`.`list_id` = 'apptstat' AND `o`.`option_id` = `e`.`pc_apptstatus`"
        . ' AND (`o`.`toggle_setting_1` = 1 OR `o`.`toggle_setting_2` = 1))';

    /** The status of an appointment with none (apptstat), which a moved appointment starts with. */
    private const NO_STATUS = '-';

    /**
     * @param string $informant the user making the change, recorded as the dialog records it (pc_informant)
     */
    public function __construct(
        private string $informant,
        private StatusTracker $statusTracker,
        private VisitListService $visitLists,
    ) {
    }

    public function find(int $eventId): ?RescheduleAppointment
    {
        // Copies of a several-provider appointment share its pc_multiple; count the ones that
        // are still there rather than trusting the number, which outlives deleted copies.
        $row = QueryUtils::querySingleRow(
            'SELECT `e`.`pc_pid`, `e`.`pc_gid`, `e`.`pc_eventDate`, `e`.`pc_recurrtype`, `e`.`pc_visit_list`,'
            . ' `e`.`pc_startTime`, `e`.`pc_duration`, `e`.`pc_alldayevent`, `e`.`pc_aid`, `e`.`pc_facility`, `e`.`pc_catid`,'
            . ' `e`.`pc_apptstatus`, `e`.`pc_hometext`,'
            . ' (' . self::SEEN . ') AS `seen`,'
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
            isBlock: self::number($row['pc_catid'] ?? null) === $this->visitLists->categoryId(),
            seen: self::number($row['seen'] ?? null) === 1,
        );
    }

    public function moveDate(int $eventId, DateTimeImmutable $from, DateTimeImmutable $to): bool
    {
        return $this->write($eventId, $from, $to, false);
    }

    public function moveVisitListPatient(int $eventId, DateTimeImmutable $from, DateTimeImmutable $to): bool
    {
        return QueryUtils::inTransaction(function () use ($eventId, $from, $to): bool {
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
            if (!$this->write($eventId, $from, $to, true, $blockStart?->format('H:i:s'))) {
                return false;
            }
            $this->visitLists->place($eventId, null, $stop > 0 ? $stop : null, $before);
            return true;
        });
    }

    public function change(int $eventId, ChangeField $field, string $expect, string $value, bool $onVisitList): bool
    {
        if ($field === ChangeField::Status) {
            // One transaction, joined by the tracker's own writes: the row stays locked until the
            // status is tracked (no other save can slip in between), and a failure in tracking
            // undoes the status too.
            return QueryUtils::inOuterTransaction(function () use ($eventId, $expect, $value, $onVisitList): bool {
                if (!$this->writeField($eventId, ChangeField::Status, $expect, $value, $onVisitList)) {
                    return false;
                }
                $this->statusTracker->track($eventId, $value);
                return true;
            });
        }
        if ($field !== ChangeField::Provider || !$onVisitList) {
            return $this->writeField($eventId, $field, $expect, $value, $onVisitList);
        }
        // A Visit List patient seen by another provider joins that provider's list that day.
        return QueryUtils::inTransaction(function () use ($eventId, $expect, $value): bool {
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
            if (!$this->writeField($eventId, ChangeField::Provider, $expect, $value, true)) {
                return false;
            }
            $this->visitLists->place($eventId, null, $stop > 0 ? $stop : null, $before);
            return true;
        });
    }

    public function moveBlock(int $eventId, DateTimeImmutable $from, DateTimeImmutable $to): bool
    {
        return $this->withPatients($eventId, $from, fn (): bool => $this->write($eventId, $from, $to, false));
    }

    public function changeBlock(int $eventId, ChangeField $field, string $expect, string $value): bool
    {
        $write = fn (): bool => $this->writeField($eventId, $field, $expect, $value, false);
        if ($field !== ChangeField::Time && $field !== ChangeField::Provider) {
            // The patients keep their facility, as they do when the dialog changes the block's.
            return $write();
        }
        $row = QueryUtils::querySingleRow('SELECT `pc_eventDate` FROM `openemr_postcalendar_events` WHERE `pc_eid` = ?', [$eventId]);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', is_array($row) ? self::text($row['pc_eventDate'] ?? null) : '');
        return $date === false ? false : $this->withPatients($eventId, $date, $write);
    }

    /**
     * Write a change to a Visit List block and move its patients after it, in one transaction
     * with the block's row locked first, so no other save of the block slips in between.
     *
     * @param callable(): bool $write the block's own change; false when nothing changed
     */
    private function withPatients(int $eventId, DateTimeImmutable $date, callable $write): bool
    {
        return QueryUtils::inTransaction(function () use ($eventId, $date, $write): bool {
            QueryUtils::querySingleRow('SELECT `pc_eid` FROM `openemr_postcalendar_events` WHERE `pc_eid` = ? FOR UPDATE', [$eventId]);
            // A single block: every date is its one date.
            $before = $this->visitLists->blockSave($eventId, VisitListRepeatScope::AllDates, $date->format('Y-m-d'));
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
     * Change one line only while it still has $expect, and the appointment is still single,
     * non-repeating, with no other providers' copies, and on (or off) a Visit List as the
     * caller found it.
     */
    private function writeField(int $eventId, ChangeField $field, string $expect, string $value, bool $onVisitList): bool
    {
        [$set, $setBinds, $where, $whereBinds] = match ($field) {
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
        };
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openemr_postcalendar_events` `e`' . self::COPIES
            . ' SET ' . $set . ', `e`.`pc_time` = NOW(), `e`.`pc_informant` = ?'
            . ' WHERE `e`.`pc_eid` = ? AND `e`.`pc_recurrtype` = 0 AND `e`.`pc_visit_list` = ?' . self::NO_COPIES
            . ' AND ' . $where,
            [...$setBinds, $this->informant, $eventId, $onVisitList ? 1 : 0, ...$whereBinds]
        );
        return QueryUtils::affectedRows() === 1;
    }

    /**
     * Move the date of the appointment only while it is still on $from, still single and
     * non-repeating, with no other providers' copies, not seen on its date, and still on (or off)
     * a Visit List as the caller found it. $startTime (H:i:s), when given, becomes its start and
     * end (a Visit List patient has no length). Its status described its old date: it starts
     * again with none.
     */
    private function write(int $eventId, DateTimeImmutable $from, DateTimeImmutable $to, bool $onVisitList, ?string $startTime = null): bool
    {
        $fromDate = $from->format('Y-m-d');
        $toDate = $to->format('Y-m-d');
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openemr_postcalendar_events` `e`' . self::COPIES . ' SET `e`.`pc_eventDate` = ?,'
            . ' `e`.`pc_endDate` = CASE WHEN `e`.`pc_endDate` = ? THEN ? ELSE `e`.`pc_endDate` END,'
            . ' `e`.`pc_startTime` = COALESCE(?, `e`.`pc_startTime`), `e`.`pc_endTime` = COALESCE(?, `e`.`pc_endTime`),'
            . ' `e`.`pc_apptstatus` = ?, `e`.`pc_time` = NOW(), `e`.`pc_informant` = ?'
            . ' WHERE `e`.`pc_eid` = ? AND `e`.`pc_eventDate` = ? AND `e`.`pc_recurrtype` = 0 AND `e`.`pc_visit_list` = ?'
            . self::NO_COPIES . ' AND NOT (' . self::SEEN . ')',
            [$toDate, $fromDate, $toDate, $startTime, $startTime, self::NO_STATUS, $this->informant, $eventId, $fromDate, $onVisitList ? 1 : 0]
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
