<?php

/**
 * The Tasks card on the patient dashboard: the patient's open tasks, most pressing first, with
 * links to the task list for this patient and to a new task for them. Added to the dashboard's
 * primary section by TasksCardSubscriber, and drawn above Messages.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards;

use OpenEMR\Events\Patient\Summary\Card\CardModel;
use OpenEMR\Task\TaskAccess;
use OpenEMR\Task\TaskActor;
use OpenEMR\Task\TaskDueFilter;
use OpenEMR\Task\TaskFilter;
use OpenEMR\Task\TaskList;
use OpenEMR\Task\TaskPage;
use OpenEMR\Task\TaskScope;
use OpenEMR\Task\TaskSummary;
use Psr\Clock\ClockInterface;

class TasksCard extends CardModel
{
    public const CARD_ID = 'card_tasks';

    /** The id of the card's body, which the dashboard saves the user's expanded state under. */
    public const EXPAND_SETTING = self::CARD_ID . '_expand';

    private const TEMPLATE_FILE = 'patient/card/tasks.html.twig';

    /** The most tasks the card lists; the rest are a click away in the task list. */
    public const LIMIT = 5;

    public function __construct(
        private readonly int $pid,
        private readonly TaskList $list,
        private readonly TaskActor $actor,
        private readonly TaskAccess $access,
        private readonly ClockInterface $clock,
        bool $initiallyCollapsed,
    ) {
        parent::__construct([
            'acl' => ['patients', 'med'],
            'initiallyCollapsed' => $initiallyCollapsed,
            'add' => false,
            'edit' => false,
            'collapse' => true,
            'templateFile' => self::TEMPLATE_FILE,
            'identifier' => self::CARD_ID,
            'title' => xl('Tasks'),
            'templateVariables' => [],
        ]);
    }

    public function getTemplateFile(): string
    {
        return self::TEMPLATE_FILE;
    }

    /**
     * The card's tasks and links. Its title counts the patient's open tasks; with none, the title
     * says so and the card starts collapsed, so it takes one line.
     *
     * @return array<string, mixed>
     */
    public function getTemplateVariables(): array
    {
        $now = $this->clock->now();
        $page = $this->list->tasks(new TaskFilter(TaskScope::All, patientId: $this->pid), $this->actor, $this->access, $now, self::LIMIT);
        $query = http_build_query(['scope' => TaskScope::All->value, 'pid' => $this->pid]);
        return [
            'id' => self::EXPAND_SETTING,
            'title' => $page->total > 0 ? xl('Tasks') . ' (' . $page->total . ')' : xl('No open tasks'),
            'initiallyCollapsed' => $page->total === 0 || $this->isInitiallyCollapsed(),
            'overdue' => $this->overdue($page, $now),
            'rows' => $page->rows,
            'total' => $page->total,
            'now' => $now,
            'listUrl' => '/interface/main/tasks/tasks.php?' . $query,
            'newUrl' => '/interface/main/tasks/tasks.php?' . $query . '&new=1',
            // The list offers its new task form only to who may add this patient's tasks.
            'mayCreate' => $this->access->mayAdd($this->pid),
        ];
    }

    /** How many of the patient's open tasks are overdue, asking again only when the card doesn't list them all. */
    private function overdue(TaskPage $page, \DateTimeImmutable $now): int
    {
        if ($page->total <= count($page->rows)) {
            return count(array_filter($page->rows, static fn(TaskSummary $row): bool => $row->isOverdue($now)));
        }
        $filter = new TaskFilter(TaskScope::All, due: TaskDueFilter::Overdue, patientId: $this->pid);
        return $this->list->tasks($filter, $this->actor, $this->access, $now, 1)->total;
    }
}
