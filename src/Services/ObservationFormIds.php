<?php

/**
 * Hands out the form_id an Observation form's rows share, so no two forms get the same one.
 *
 * The rows of one Observation form share a form_id that the forms registry points at. Writers
 * used to choose MAX + 1 over form_observation, which two saves running at once could both
 * choose. This takes the next value from the form_observation_sequence row instead, in one
 * UPDATE that locks the row until the caller's transaction ends, so a concurrent save waits and
 * then gets the value after. It never gives a value at or below the largest form_observation id
 * it reads, so a sequence behind the table (an install restored from older data) cannot hand out
 * a used one.
 *
 * It starts no transaction: it runs inside the caller's, and a rollback gives the value back.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;

final readonly class ObservationFormIds
{
    public const SEQUENCE_TABLE = 'form_observation_sequence';

    public function next(): int
    {
        // Read on its own, without a lock. A subquery inside the UPDATE takes a shared lock on
        // the end of form_observation, which would keep every other insert into it waiting until
        // the caller's transaction ends. The sequence row's lock is what keeps two callers apart;
        // this guard is only for a sequence left behind the table, which a snapshot read catches.
        $read = QueryUtils::querySingleRow('SELECT COALESCE(MAX(`id`), 0) AS `largest` FROM `form_observation`', [], false);
        $largest = is_array($read) ? self::int($read['largest'] ?? null) ?? 0 : 0;
        QueryUtils::sqlStatementThrowException(
            'UPDATE `' . self::SEQUENCE_TABLE . '` SET `id` = LAST_INSERT_ID(GREATEST(`id` + 1, ?))',
            [$largest + 1],
            true
        );
        // ROW_COUNT() is about the UPDATE: with no row it changed nothing, and LAST_INSERT_ID()
        // would be left over from an earlier statement. Neither statement is audit logged, so
        // no log insert runs between them to change either value.
        $row = QueryUtils::querySingleRow('SELECT ROW_COUNT() AS `changed`, LAST_INSERT_ID() AS `next`', [], false);
        $changed = is_array($row) ? self::int($row['changed'] ?? null) : null;
        $next = is_array($row) ? self::int($row['next'] ?? null) : null;
        if ($changed !== 1 || $next === null || $next <= 0) {
            throw new \RuntimeException('The ' . self::SEQUENCE_TABLE . ' table needs exactly one row to take an Observation form id from.');
        }

        return $next;
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? intval($value) : null);
    }
}
