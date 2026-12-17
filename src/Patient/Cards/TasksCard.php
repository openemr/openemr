<?php

/**
 * The Tasks card on the patient dashboard: the patient's open tasks, most pressing first, with
 * links to the task list for this patient and to a new task for them. Added to the dashboard's
 * secondary section by TasksCardSubscriber.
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
use OpenEMR\Task\TaskFilter;
use OpenEMR\Task\TaskList;
use OpenEMR\Task\TaskScope;
use Psr\Clock\ClockInterface;

class TasksCard extends CardModel
{
    public const CARD_ID = 'card_tasks';

    private const TEMPLATE_FILE = 'patient/card/tasks.html.twig';

    /** The most tasks the card lists; the rest are a click away in the task list. */
    public const LIMIT = 10;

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
     * @return array<string, mixed>
     */
    public function getTemplateVariables(): array
    {
        $now = $this->clock->now();
        $page = $this->list->tasks(new TaskFilter(TaskScope::All, patientId: $this->pid), $this->actor, $this->access, $now, self::LIMIT);
        $query = http_build_query(['scope' => TaskScope::All->value, 'pid' => $this->pid]);
        return [
            'rows' => $page->rows,
            'total' => $page->total,
            'now' => $now,
            'listUrl' => '/interface/main/tasks/tasks.php?' . $query,
            'newUrl' => '/interface/main/tasks/tasks.php?' . $query . '&new=1',
            // The list offers its new task form only to who may add this patient's tasks.
            'mayCreate' => $this->access->mayAdd($this->pid),
        ];
    }
}
