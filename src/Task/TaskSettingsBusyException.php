<?php

/**
 * A change to the task settings couldn't wait any longer for the sweep that is running; nothing was
 * saved, and the person can try again in a moment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final class TaskSettingsBusyException extends \RuntimeException
{
}
