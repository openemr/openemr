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

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;

final class NamedTaskSettingsLock implements TaskSettingsLock
{
    /** The lock's name: the database's, so it is per site, cut to the 64 characters a name may have. */
    private const NAME = "LEFT(CONCAT(DATABASE(), ':openemr-task-settings'), 64)";

    /**
     * Whether a list id is the Task Queues list (task_queue), whose changes take the lock, as the
     * database matches it: its collation ignores case and trailing spaces, so 'TASK_QUEUE ' is it.
     */
    public static function isTaskQueueList(string $listId): bool
    {
        $matched = QueryUtils::fetchSingleValue(
            "SELECT EXISTS (SELECT 1 FROM list_options WHERE list_id = 'task_queue' AND list_id = ?) AS matched",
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
