<?php

/**
 * What administrators and users set up around the task list, and the figures they read: who
 * covers whom while away, the ready-made tasks, and how each queue's work stands.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

interface TaskSettings
{
    /** How many days back the report counts work done. */
    public const REPORT_DAYS = 30;

    /** Who covers this user's tasks, set for now or later, or null. */
    public function coverageOf(int $userId): ?TaskCoverage;

    /**
     * Whom this user covers during this day.
     *
     * @return list<TaskCoverage>
     */
    public function coveringFor(int $userId, \DateTimeImmutable $day): array;

    /** Sets who covers this user and when, replacing what was set. */
    public function setCoverage(TaskCoverage $coverage): void;

    /** Ends this user's coverage. */
    public function clearCoverage(int $userId): void;

    /**
     * The ready-made tasks, by title; only the ones offered unless all are asked for.
     *
     * @return list<TaskTemplate>
     */
    public function templates(bool $all = false): array;

    /**
     * Stores a template, adding it when it has no id.
     *
     * @throws \DomainException for a queue that isn't an active one
     */
    public function saveTemplate(TaskTemplate $template): void;

    /**
     * How each queue's work stands, as this user may see it: the active queues in list order, then
     * the tasks in no queue.
     *
     * @return list<TaskQueueFigures>
     */
    public function queueFigures(TaskAccess $access, \DateTimeImmutable $now): array;
}
