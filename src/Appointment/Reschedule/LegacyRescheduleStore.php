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
        $row = QueryUtils::querySingleRow(
            'SELECT `pc_eid`, `pc_pid`, `pc_gid`, `pc_eventDate`, `pc_recurrtype`, `pc_multiple`,'
            . ' `pc_visit_list`, `pc_visit_stop` FROM `openemr_postcalendar_events` WHERE `pc_eid` = ?',
            [$eventId]
        );
        if (!is_array($row)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', self::text($row['pc_eventDate'] ?? null));
        if ($date === false) {
            return null;
        }
        $stop = self::number($row['pc_visit_stop'] ?? null);
        return new RescheduleAppointment(
            eventId: $eventId,
            patientId: self::number($row['pc_pid'] ?? null),
            groupId: self::number($row['pc_gid'] ?? null),
            date: $date,
            repeats: self::number($row['pc_recurrtype'] ?? null) !== 0,
            hasCopies: self::number($row['pc_multiple'] ?? null) > 0,
            onVisitList: self::number($row['pc_visit_list'] ?? null) === 1,
            visitStop: $stop > 0 ? $stop : null,
        );
    }

    public function moveDate(int $eventId, DateTimeImmutable $from, DateTimeImmutable $to): bool
    {
        $fromDate = $from->format('Y-m-d');
        $toDate = $to->format('Y-m-d');
        QueryUtils::sqlStatementThrowException(
            'UPDATE `openemr_postcalendar_events` SET `pc_eventDate` = ?,'
            . ' `pc_endDate` = CASE WHEN `pc_endDate` = ? THEN ? ELSE `pc_endDate` END,'
            . ' `pc_time` = NOW(), `pc_informant` = ?'
            . ' WHERE `pc_eid` = ? AND `pc_eventDate` = ? AND `pc_recurrtype` = 0',
            [$toDate, $fromDate, $toDate, $this->informant, $eventId, $fromDate]
        );
        return QueryUtils::affectedRows() === 1;
    }

    public function moveVisitListPatient(int $eventId, DateTimeImmutable $from, DateTimeImmutable $to, ?int $stop): bool
    {
        return QueryUtils::inTransaction(function () use ($eventId, $from, $to, $stop): bool {
            $before = $this->visitLists->copiesBefore($eventId);
            if (!$this->moveDate($eventId, $from, $to)) {
                return false;
            }
            $this->visitLists->place($eventId, null, $stop, $before);
            return true;
        });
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
