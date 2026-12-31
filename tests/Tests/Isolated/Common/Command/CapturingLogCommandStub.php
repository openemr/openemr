<?php

/**
 * Stub variant that captures the log path the command would write to without
 *
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command;

/**
 * Stub variant that captures the log path the command would write to without
 * actually touching the filesystem.
 */
class CapturingLogCommandStub extends PhoneNotificationCommandStub
{
    public ?string $logPath = null;

    protected function writeLog(?string $path, string $data): void
    {
        $this->logPath = $path;
        parent::writeLog($path, $data);
    }
}
