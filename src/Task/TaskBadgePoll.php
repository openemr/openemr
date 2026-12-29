<?php

/**
 * What the tab bar's background poll (library/ajax/dated_reminders_counter.php) adds for the
 * Tasks button: the count with tasks on; an empty count with them turned off, so a button that
 * showed one clears without a reload; nothing when the count can't be read (a database not yet
 * upgraded to the task tables, say), so the button keeps what it showed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use OpenEMR\Common\Database\SqlQueryException;
use Psr\Log\LoggerInterface;

final readonly class TaskBadgePoll
{
    /**
     * @param bool $enabled whether tasks are on (Administration > Config > Features > Disable Tasks)
     */
    public function __construct(private TaskBadge $badge, private bool $enabled, private LoggerInterface $logger)
    {
    }

    /**
     * The Tasks button's part of the poll's answer.
     *
     * @return array{taskCount?: string, taskOverdue?: bool}
     */
    public function counts(int $userId, TaskAccess $access): array
    {
        if (!$this->enabled) {
            return ['taskCount' => '', 'taskOverdue' => false];
        }
        try {
            return $this->badge->forUser($userId, $access);
        } catch (SqlQueryException $e) {
            $this->logger->error('Tasks: the task count could not be read', ['exception' => $e]);
            return [];
        }
    }
}
