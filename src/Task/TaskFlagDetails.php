<?php

/**
 * The patient flag a flag task is about, read when the task is opened rather than copied into it,
 * so a flag later limited to some users (its ACO) is shown only to them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskFlagDetails
{
    /**
     * @param string $flagTitle   the flag, such as Interpreter needed
     * @param string $answerTitle the answer, such as Yes
     * @param string $actionText  what staff should do for that answer; empty when it says nothing
     * @param string $acoSpec     the flag's ACO ("section|value"), empty when everyone may see it
     * @param ?\DateTimeImmutable $expiresAt when the answer lapses, for a renew task
     */
    public function __construct(
        public string $flagTitle,
        public string $answerTitle,
        public string $actionText,
        public string $acoSpec,
        public ?\DateTimeImmutable $expiresAt = null,
    ) {
    }
}
