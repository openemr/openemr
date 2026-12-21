<?php

/**
 * TaskSettingsLock as a database named lock (GET_LOCK), one per database, so sites sharing a
 * server don't hold each other's. The database lets it go if the connection holding it ends.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use Composer\Pcre\Preg;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;

final class NamedTaskSettingsLock implements TaskSettingsLock
{
    /**
     * The lock's name, per site: a hash of the database's name, which keeps it within the 64
     * characters a lock name may have however long the database's name is, and keeps apart two
     * databases whose names differ only in case, which MariaDB's lock names (compared without case)
     * wouldn't.
     */
    private const NAME = "CONCAT('openemr-task-settings:', SHA1(DATABASE()))";

    /**
     * Whether a list id is the Task Queues list (task_queue), whose changes take the lock, as the
     * database matches it: compared under list_options.list_id's own character set and collation,
     * which ignore case and trailing spaces by default, so 'TASK_QUEUE ' is it. It doesn't depend
     * on the list having any options, so the first queue added to an emptied list takes the lock too.
     */
    public static function isTaskQueueList(string $listId): bool
    {
        $column = QueryUtils::querySingleRow(
            'SELECT CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation, CHARACTER_MAXIMUM_LENGTH AS length'
                . " FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'list_options' AND COLUMN_NAME = 'list_id'",
            []
        );
        $charset = is_array($column) && is_string($column['charset'] ?? null) ? $column['charset'] : '';
        $collation = is_array($column) && is_string($column['collation'] ?? null) ? $column['collation'] : '';
        $length = is_array($column) && is_numeric($column['length'] ?? null) ? (int)$column['length'] : 0;
        if (!Preg::isMatch('/^\w+$/', $charset) || !Preg::isMatch('/^\w+$/', $collation) || $length < 1) {
            // No collation to match by: the plain comparison, never a lock skipped for an exact id.
            return $listId === 'task_queue';
        }
        // Compared as the column would store it: cut to its length, as a save outside strict mode
        // cuts a longer id, so an id that becomes task_queue when stored takes the lock too. The
        // names are read from the schema and checked as bare words above, and the length is an
        // int, so they are safe to place in the SQL.
        $matched = QueryUtils::fetchSingleValue(
            "SELECT LEFT(CONVERT(? USING $charset), $length) COLLATE $collation = CONVERT('task_queue' USING $charset) COLLATE $collation AS matched",
            'matched',
            [$listId]
        );
        return is_numeric($matched) && (int)$matched === 1;
    }

    /** Takes the lock with GET_LOCK, waiting up to that many seconds; false when another connection holds it. */
    public function acquire(int $waitSeconds): bool
    {
        $got = QueryUtils::fetchSingleValue('SELECT GET_LOCK(' . self::NAME . ', ?) AS got', 'got', [max(0, $waitSeconds)]);
        return is_numeric($got) && (int)$got === 1;
    }

    /**
     * Lets it go with RELEASE_LOCK; letting go a lock not held does nothing. A failure isn't passed
     * on, so it can't replace the sweep's report or a save's result.
     */
    public function release(): void
    {
        try {
            QueryUtils::sqlStatementThrowException('DO RELEASE_LOCK(' . self::NAME . ')');
        } catch (SqlQueryException) {
            // The connection is failing, and MySQL lets a named lock go when its connection ends.
        }
    }
}
