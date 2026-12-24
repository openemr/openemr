<?php

/**
 * A task changed between being read and a write that depended on that read; thrown to roll the
 * transaction back, and caught where the write was asked for.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

final class TaskOvertakenException extends \RuntimeException
{
}
