<?php

/**
 * The providers the appointment editor offers.
 *
 * Every active provider, plus, when editing an appointment, that appointment's own
 * providers even if they are no longer active. Without them the editor preselects
 * another provider, and saving silently moves the appointment to them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment;

use OpenEMR\Common\Database\QueryUtils;

final class AppointmentProviders
{
    /**
     * Rows for the editor's provider list, sorted by name. A multi-provider appointment
     * keeps every provider that shares its pc_multiple key.
     *
     * @param int $eid The appointment being edited, or 0 for a new one.
     * @return list<array{id: int, fname: string, lname: string, active: bool}>
     */
    public static function forEditor(int $eid): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                id,
                fname,
                lname,
                active
            FROM users
            WHERE
                (authorized != 0 AND active = 1)
                OR id IN (
                    SELECT e.pc_aid
                    FROM openemr_postcalendar_events AS e
                    JOIN openemr_postcalendar_events AS edited ON edited.pc_eid = ?
                    WHERE
                        e.pc_eid = edited.pc_eid
                        OR (edited.pc_multiple != 0 AND e.pc_multiple = edited.pc_multiple)
                )
            ORDER BY lname, fname
            SQL,
            [$eid]
        );
        return self::fromRows($rows);
    }

    /**
     * @param list<array<mixed>> $rows users rows with id, fname, lname and active columns
     * @return list<array{id: int, fname: string, lname: string, active: bool}>
     * @throws \UnexpectedValueException when an id or active value is not an integer
     */
    public static function fromRows(array $rows): array
    {
        $providers = [];
        foreach ($rows as $row) {
            $providers[] = [
                'id' => self::int($row['id'] ?? null),
                'fname' => is_string($row['fname'] ?? null) ? $row['fname'] : '',
                'lname' => is_string($row['lname'] ?? null) ? $row['lname'] : '',
                'active' => self::int($row['active'] ?? null) === 1,
            ];
        }
        return $providers;
    }

    private static function int(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        throw new \UnexpectedValueException('Expected an integer column value');
    }
}
