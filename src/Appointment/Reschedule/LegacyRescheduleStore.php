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
use OpenEMR\Appointment\VisitList\VisitListService;
use OpenEMR\Common\Database\QueryUtils;

final readonly class LegacyRescheduleStore implements RescheduleStore
{
    /**
     * @param string $informant the user making the change, recorded as the dialog records it (pc_informant)
     */
    public function __construct(
        private string $informant,
        private StatusTracker $statusTracker,
        private VisitListService $visitLists = new VisitListService(),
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
            if (!$this->writeField($eventId, $field, $expect, $value, $onVisitList)) {
                return false;
            }
            $this->statusTracker->track($eventId, $value);
            return true;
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

    /**
     * Change one line only while it still has $expect, and the appointment is still single,
     * non-repeating, and on (or off) a Visit List as the caller found it.
     */
    private function writeField(int $eventId, ChangeField $field, string $expect, string $value, bool $onVisitList): bool
    {
        [$set, $setBinds, $where, $whereBinds] = match ($field) {
            ChangeField::Time => [
                '`pc_startTime` = ?, `pc_endTime` = ADDTIME(?, SEC_TO_TIME(`pc_duration`))',
                [$value . ':00', $value . ':00'],
                '`pc_startTime` = ? AND `pc_alldayevent` = 0',
                [$expect . ':00'],
            ],
            ChangeField::Provider => ['`pc_aid` = ?', [$value], '`pc_aid` = ?', [$expect]],
            ChangeField::Facility => ['`pc_facility` = ?', [$value], '`pc_facility` = ?', [$expect]],
            // A title that was the category's name follows it, as the appointment dialog does.
            ChangeField::Category => [
                '`pc_title` = CASE WHEN `pc_title` = (SELECT `pc_catname` FROM `openemr_postcalendar_categories` WHERE `pc_catid` = ?)'
                . ' THEN (SELECT `pc_catname` FROM `openemr_postcalendar_categories` WHERE `pc_catid` = ?) ELSE `pc_title` END,'
                . ' `pc_catid` = ?',
                [$expect, $value, $value],
                '`pc_catid` = ?',
                [$expect],
            ],
            ChangeField::Status => ['`pc_apptstatus` = ?', [$value], '`pc_apptstatus` = ?', [$expect]],
            ChangeField::Comment => ['`pc_hometext` = ?', [$value], "COALESCE(`pc_hometext`, '') = ?", [$expect]],
        };
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openemr_postcalendar_events` SET ' . $set . ', `pc_time` = NOW(), `pc_informant` = ?'
            . ' WHERE `pc_eid` = ? AND `pc_recurrtype` = 0 AND `pc_visit_list` = ? AND ' . $where,
            [...$setBinds, $this->informant, $eventId, $onVisitList ? 1 : 0, ...$whereBinds]
        );
        return QueryUtils::affectedRows() === 1;
    }

    /**
     * Move the date of the appointment only while it is still on $from, still single and
     * non-repeating, and still on (or off) a Visit List as the caller found it. $startTime
     * (H:i:s), when given, becomes its start and end (a Visit List patient has no length).
     */
    private function write(int $eventId, DateTimeImmutable $from, DateTimeImmutable $to, bool $onVisitList, ?string $startTime = null): bool
    {
        $fromDate = $from->format('Y-m-d');
        $toDate = $to->format('Y-m-d');
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openemr_postcalendar_events` SET `pc_eventDate` = ?,'
            . ' `pc_endDate` = CASE WHEN `pc_endDate` = ? THEN ? ELSE `pc_endDate` END,'
            . ' `pc_startTime` = COALESCE(?, `pc_startTime`), `pc_endTime` = COALESCE(?, `pc_endTime`),'
            . ' `pc_time` = NOW(), `pc_informant` = ?'
            . ' WHERE `pc_eid` = ? AND `pc_eventDate` = ? AND `pc_recurrtype` = 0 AND `pc_visit_list` = ?',
            [$toDate, $fromDate, $toDate, $startTime, $startTime, $this->informant, $eventId, $fromDate, $onVisitList ? 1 : 0]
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
