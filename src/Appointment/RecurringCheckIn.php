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
     * Writes the series' new repeat settings (with the day excluded) if its patient and repeat
     * settings are still the ones read. False when the series changed or is gone, and the
     * caller adds no checked-in appointment.
     *
     * @param int          $eventId       the series (pc_eid)
     * @param array<mixed> $seen          the series row as read
     * @param string       $newRecurrspec the repeat settings to write
     */
    public static function excludeDay(int $eventId, array $seen, string $newRecurrspec): bool
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE openemr_postcalendar_events SET pc_recurrspec = ? WHERE pc_eid = ? AND pc_pid <=> ? AND pc_recurrspec <=> ?',
            [$newRecurrspec, $eventId, self::seen($seen, 'pc_pid'), self::seen($seen, 'pc_recurrspec')]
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
