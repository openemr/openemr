<?php

/**
 * The task count on the tab bar: the open tasks in the signed-in user's inbox, and whether any is
 * overdue. The tab bar's background poll (library/ajax/dated_reminders_counter.php) asks for it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use Psr\Clock\ClockInterface;

final readonly class TaskBadge
{
    public function __construct(private TaskList $list, private ClockInterface $clock)
    {
    }

    /**
     * The badge's text (the count, or '' to hide the badge) and whether it shows as overdue.
     *
     * @return array{taskCount: string, taskOverdue: bool}
     */
    public function forUser(int $userId, TaskAccess $access): array
    {
        $actor = $access->any() ? $this->list->actor($userId) : null;
        if ($actor === null) {
            return ['taskCount' => '', 'taskOverdue' => false];
        }
        $counts = $this->list->inboxCounts($actor, $access, $this->clock->now());
        // What needs the user: the inbox's open tasks, and tasks they asked for that someone closed.
        $count = $counts['open'] + $counts['updates'];
        return [
            'taskCount' => $count > 0 ? (string)$count : '',
            'taskOverdue' => $counts['overdue'] > 0,
        ];
    }
}
