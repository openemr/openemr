<?php

/**
 * Thrown by a background service that chose not to do its work this run (something it shares is
 * busy, say), so the runner reports it as deferred rather than executed, and not as an error.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Background;

final class BackgroundServiceDeferredException extends \RuntimeException
{
}
