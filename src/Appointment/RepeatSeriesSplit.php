<?php

/**
 * Saves a change to one date ("Current") or to one date and those after it ("Future") of a
 * repeating appointment: takes the dates out of the series and saves the appointments that
 * replace them.
 *
 * Both happen in one transaction. If the replacement can't be saved, the series keeps its dates,
 * so an appointment is never lost from the schedule.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment;

use Closure;
use DateTimeImmutable;
use DomainException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\AppointmentService;

final readonly class RepeatSeriesSplit
{
    /**
     * @param Closure(array<mixed>): int       $insert saves a replacement and returns its pc_eid. It runs
     *                                                 inside the transaction, so it must throw when it
     *                                                 fails and must not tell listeners.
     * @param Closure(int, array<mixed>): void $track  runs for each replacement once all are committed,
     *                                                 with its pc_eid (the Flow Board, whose listeners
     *                                                 hear of it)
     */
    public function __construct(
        private Closure $insert,
        private Closure $track,
    ) {
    }

    /**
     * The date the editor was opened on, which the split is made at.
     *
     * @throws DomainException when it isn't a date, before anything is saved
     */
    public static function date(string $selectedDate): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDate);
        if ($date === false || $date->format('Y-m-d') !== $selectedDate) {
            throw new DomainException('A repeating appointment can only be split at a date');
        }
        return $date;
    }

    /**
     * Replaces the series' appointment on one date.
     *
     * @param int                               $eventId      a row of the series
     * @param Closure(): iterable<array<mixed>> $replacements what $insert saves, worked out inside the transaction
     */
    public function current(int $eventId, DateTimeImmutable $date, Closure $replacements): void
    {
        $this->split($replacements, static function () use ($eventId, $date): void {
            foreach (self::seriesRows($eventId) as $rowId) {
                // Locked, so a date another save excludes at the same time isn't lost.
                $recurrspec = QueryUtils::fetchSingleValue(
                    'SELECT pc_recurrspec FROM openemr_postcalendar_events WHERE pc_eid = ? FOR UPDATE',
                    'pc_recurrspec',
                    [$rowId]
                );
                QueryUtils::sqlStatementThrowException(
                    'UPDATE openemr_postcalendar_events SET pc_recurrspec = ? WHERE pc_eid = ?',
                    [AppointmentService::withExcludedDate($recurrspec, $date->format('Ymd')), $rowId]
                );
            }
        });
    }

    /**
     * Replaces the series from one date on.
     *
     * @param int                               $eventId      a row of the series
     * @param bool                              $wholeSeries  the date is the series' first, so no date is
     *                                                        left and its rows are deleted
     * @param Closure(): iterable<array<mixed>> $replacements what $insert saves, worked out inside the transaction
     */
    public function future(int $eventId, DateTimeImmutable $date, bool $wholeSeries, Closure $replacements): void
    {
        $this->split($replacements, static function () use ($eventId, $date, $wholeSeries): void {
            foreach (self::seriesRows($eventId) as $rowId) {
                if ($wholeSeries) {
                    QueryUtils::sqlStatementThrowException('DELETE FROM openemr_postcalendar_events WHERE pc_eid = ?', [$rowId]);
                    continue;
                }
                QueryUtils::sqlStatementThrowException(
                    'UPDATE openemr_postcalendar_events SET pc_endDate = ? WHERE pc_eid = ?',
                    [$date->modify('-1 day')->format('Y-m-d'), $rowId]
                );
            }
        });
    }

    /**
     * @param Closure(): iterable<array<mixed>> $replacements
     * @param Closure(): void                   $changeSeries
     * @throws DomainException when there is no replacement (no provider was posted)
     */
    private function split(Closure $replacements, Closure $changeSeries): void
    {
        $saved = QueryUtils::inOuterTransaction(function () use ($replacements, $changeSeries): array {
            $changeSeries();
            $saved = [];
            foreach ($replacements() as $replacement) {
                $saved[] = [($this->insert)($replacement), $replacement];
            }
            if ($saved === []) {
                throw new DomainException('Nothing replaces the dates taken out of the repeating appointment');
            }
            return $saved;
        });
        foreach ($saved as [$eventId, $replacement]) {
            ($this->track)($eventId, $replacement);
        }
    }

    /**
     * The series' rows: one for each of its providers (they share pc_multiple), or the row alone.
     * Read without locks and changed by pc_eid, because pc_multiple has no index: changing rows by
     * it would lock other appointments until the commit.
     *
     * @return list<int>
     */
    private static function seriesRows(int $eventId): array
    {
        $multiple = QueryUtils::fetchSingleValue(
            'SELECT pc_multiple FROM openemr_postcalendar_events WHERE pc_eid = ?',
            'pc_multiple',
            [$eventId]
        );
        if (!is_numeric($multiple) || (int) $multiple === 0) {
            return [$eventId];
        }
        $rows = QueryUtils::fetchTableColumn(
            'SELECT pc_eid FROM openemr_postcalendar_events WHERE pc_multiple = ? ORDER BY pc_eid',
            'pc_eid',
            [(int) $multiple]
        );
        return array_map(intval(...), array_values(array_filter($rows, is_numeric(...))));
    }
}
