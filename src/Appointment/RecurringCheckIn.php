<?php

/**
 * RecurringCheckIn
 *
 * Front Payment's check-in of one day of a repeating appointment (update_event() in
 * library/encounter_events.inc.php) takes that day out of the series and adds the checked-in
 * appointment in its place. This writes the first step only if the series is still as it was
 * read, so a series saved meanwhile (another patient, other repeat settings) isn't changed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment;

use OpenEMR\Common\Database\QueryUtils;

final class RecurringCheckIn
{
    /**
     * The columns the checked-in appointment copies from the series (or that decide whether it
     * may), which a save made after the series was read may have changed.
     */
    private const COMPARED = ['pc_pid', 'pc_recurrspec', 'pc_sharing', 'pc_informant', 'pc_hometext', 'pc_followup_interval'];

    /**
     * Writes the series' new repeat settings (with the day excluded) if the series is still as
     * read: the same patient and repeat settings, and the same sharing, author, comment and
     * follow-up that the checked-in appointment copies. False when the series changed or is gone,
     * and the caller adds no checked-in appointment.
     *
     * @param int          $eventId       the series (pc_eid)
     * @param array<mixed> $seen          the series row as read
     * @param string       $newRecurrspec the repeat settings to write
     */
    public static function excludeDay(int $eventId, array $seen, string $newRecurrspec): bool
    {
        $where = implode(' AND ', array_map(static fn(string $column): string => "`$column` <=> ?", self::COMPARED));
        QueryUtils::sqlStatementThrowException(
            "UPDATE openemr_postcalendar_events SET pc_recurrspec = ? WHERE pc_eid = ? AND $where",
            [$newRecurrspec, $eventId, ...array_map(static fn(string $column): ?string => self::seen($seen, $column), self::COMPARED)]
        );
        return QueryUtils::affectedRows() === 1;
    }

    /**
     * A column of the row as read: the text the database gave, or null for NULL.
     *
     * @param array<mixed> $row
     */
    private static function seen(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;
        if (is_int($value)) {
            return (string) $value;
        }
        return is_string($value) ? $value : null;
    }
}
