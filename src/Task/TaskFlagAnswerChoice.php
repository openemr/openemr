<?php

/**
 * A patient flag answer an administrator can tick on the Task queues page, so that giving a
 * patient that answer opens a task (task_flag_answer).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskFlagAnswerChoice
{
    /**
     * @param int $optionId patient_flag_option.id
     * @param string $flag the flag's title, such as Interpreter needed
     * @param string $answer the answer's title, such as Yes
     * @param string $action what staff should do for it (the answer's action text), or empty
     * @param bool $opensTask whether giving a patient this answer opens a task
     */
    public function __construct(
        public int $optionId,
        public string $flag,
        public string $answer,
        public string $action,
        public bool $opensTask,
    ) {
    }
}
