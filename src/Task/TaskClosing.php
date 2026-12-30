<?php

/**
 * When a task was last closed and by whom, from its history (the latest status change), so a
 * repeat made later (by the sweep) still starts from the close, not from when it runs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final readonly class TaskClosing
{
    /**
     * @param \DateTimeImmutable $at       when the status change was made
     * @param ?int               $byUserId users.id of who made it; null for the API or OpenEMR itself
     */
    public function __construct(
        public \DateTimeImmutable $at,
        public ?int $byUserId,
    ) {
    }
}
