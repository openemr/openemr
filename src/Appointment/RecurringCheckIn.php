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

use DateTimeImmutable;
use OpenEMR\Common\Database\QueryUtils;

final class RecurringCheckIn
{
    /**
     * Writes the series' new repeat settings (with the day excluded) if the series is still as
     * read: the same patient, repeat type and repeat settings, and the same values the checked-in appointment
     * copies from it (provider, category, title, times, facilities, provider group, sharing,
     * author, comment and follow-up) and the dates the day must fall within (see hasDay()), byte for byte. False when the series changed or is gone, and the caller adds no
     * checked-in appointment.
     *
     * @param int          $eventId       the series (pc_eid)
     * @param array<mixed> $seen          the series row as read
     * @param string       $newRecurrspec the repeat settings to write
     */
    public static function excludeDay(int $eventId, array $seen, string $newRecurrspec): bool
    {
        QueryUtils::sqlStatementThrowException(
            // MYSQL: sqruff does not parse the NULL-safe <=>.
            <<<'MYSQL'
            UPDATE openemr_postcalendar_events SET pc_recurrspec = ?
            WHERE
                pc_eid = ?
                AND BINARY pc_pid <=> BINARY ?
                AND BINARY pc_recurrtype <=> BINARY ?
                AND BINARY pc_recurrspec <=> BINARY ?
                AND BINARY pc_sharing <=> BINARY ?
                AND BINARY pc_informant <=> BINARY ?
                AND BINARY pc_hometext <=> BINARY ?
                AND BINARY pc_followup_interval <=> BINARY ?
                AND BINARY pc_aid <=> BINARY ?
                AND BINARY pc_catid <=> BINARY ?
                AND BINARY pc_title <=> BINARY ?
                AND BINARY pc_alldayevent <=> BINARY ?
                AND BINARY pc_apptstatus <=> BINARY ?
                AND BINARY pc_prefcatid <=> BINARY ?
                AND BINARY pc_facility <=> BINARY ?
                AND BINARY pc_billing_location <=> BINARY ?
                AND BINARY pc_duration <=> BINARY ?
                AND BINARY pc_startTime <=> BINARY ?
                AND BINARY pc_endTime <=> BINARY ?
                AND BINARY pc_multiple <=> BINARY ?
                AND BINARY pc_eventDate <=> BINARY ?
                AND BINARY pc_endDate <=> BINARY ?
            MYSQL,
            [
                $newRecurrspec,
                $eventId,
                self::seen($seen, 'pc_pid'),
                self::seen($seen, 'pc_recurrtype'),
                self::seen($seen, 'pc_recurrspec'),
                self::seen($seen, 'pc_sharing'),
                self::seen($seen, 'pc_informant'),
                self::seen($seen, 'pc_hometext'),
                self::seen($seen, 'pc_followup_interval'),
                self::seen($seen, 'pc_aid'),
                self::seen($seen, 'pc_catid'),
                self::seen($seen, 'pc_title'),
                self::seen($seen, 'pc_alldayevent'),
                self::seen($seen, 'pc_apptstatus'),
                self::seen($seen, 'pc_prefcatid'),
                self::seen($seen, 'pc_facility'),
                self::seen($seen, 'pc_billing_location'),
                self::seen($seen, 'pc_duration'),
                self::seen($seen, 'pc_startTime'),
                self::seen($seen, 'pc_endTime'),
                self::seen($seen, 'pc_multiple'),
                self::seen($seen, 'pc_eventDate'),
                self::seen($seen, 'pc_endDate'),
            ]
        );
        return QueryUtils::affectedRows() === 1;
    }

    /**
     * Whether $day is still one of the series' days: it still repeats, from its first date to
     * its end date (none is 0000-00-00 or NULL), and not already excluded (exdate), as a
     * check-in, a Current save or a Future save that ended the series may have done after the
     * day was chosen.
     *
     * @param array<mixed> $seen the series row as read
     */
    public static function hasDay(array $seen, DateTimeImmutable $day): bool
    {
        // A series saved as a single appointment has no days to take one out of.
        $repeats = self::seen($seen, 'pc_recurrtype');
        if ($repeats === null || !ctype_digit($repeats) || (int) $repeats === 0) {
            return false;
        }
        $date = $day->format('Y-m-d');
        $first = self::seen($seen, 'pc_eventDate');
        $last = self::seen($seen, 'pc_endDate');
        if ($first === null || $date < $first || ($last !== null && $last !== '0000-00-00' && $date > $last)) {
            return false;
        }
        $spec = unserialize(self::seen($seen, 'pc_recurrspec') ?? '', ['allowed_classes' => false]);
        $excluded = is_array($spec) && is_string($spec['exdate'] ?? null) ? explode(',', $spec['exdate']) : [];
        return !in_array($day->format('Ymd'), $excluded, true);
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
