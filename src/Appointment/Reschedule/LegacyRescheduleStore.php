<?php

/**
 * LegacyRescheduleStore
 *
 * RescheduleStore on openemr_postcalendar_events, with Visit List patients placed by
 * VisitListService the way the appointment dialog places them.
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
        private VisitListService $visitLists = new VisitListService(),
    ) {
    }

    public function find(int $eventId): ?RescheduleAppointment
    {
        // Copies of a several-provider appointment share its pc_multiple; count the ones that
        // are still there rather than trusting the number, which outlives deleted copies.
        $row = QueryUtils::querySingleRow(
            'SELECT `e`.`pc_pid`, `e`.`pc_gid`, `e`.`pc_eventDate`, `e`.`pc_recurrtype`, `e`.`pc_visit_list`,'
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
                'SELECT `pc_visit_stop` FROM `openemr_postcalendar_events`'
                . ' WHERE `pc_eid` = ? AND `pc_eventDate` = ? AND `pc_recurrtype` = 0 AND `pc_visit_list` = 1'
                . ' FOR UPDATE',
                [$eventId, $from->format('Y-m-d')]
            );
            if (!is_array($row)) {
                return false;
            }
            $stop = self::number($row['pc_visit_stop'] ?? null);
            $before = $this->visitLists->copiesBefore($eventId);
            if (!$this->write($eventId, $from, $to, true)) {
                return false;
            }
            $this->visitLists->place($eventId, null, $stop > 0 ? $stop : null, $before);
            return true;
        });
    }

    /**
     * Move the date of the appointment only while it is still on $from, still single and
     * non-repeating, and still on (or off) a Visit List as the caller found it.
     */
    private function write(int $eventId, DateTimeImmutable $from, DateTimeImmutable $to, bool $onVisitList): bool
    {
        $fromDate = $from->format('Y-m-d');
        $toDate = $to->format('Y-m-d');
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openemr_postcalendar_events` SET `pc_eventDate` = ?,'
            . ' `pc_endDate` = CASE WHEN `pc_endDate` = ? THEN ? ELSE `pc_endDate` END,'
            . ' `pc_time` = NOW(), `pc_informant` = ?'
            . ' WHERE `pc_eid` = ? AND `pc_eventDate` = ? AND `pc_recurrtype` = 0 AND `pc_visit_list` = ?',
            [$toDate, $fromDate, $toDate, $this->informant, $eventId, $fromDate, $onVisitList ? 1 : 0]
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
