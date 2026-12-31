<?php

/**
 * Recording PortalAuditLogger that captures every portalLog call for assertions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Unit\Portal;

use OpenEMR\Controllers\Portal\PortalAuditLogger;

/**
 * Recording PortalAuditLogger that captures every portalLog call for assertions.
 */
final class RecordingPortalAuditLogger implements PortalAuditLogger
{
    /** @var list<array{event: string, patientId: mixed, comments: string, binds: string, success: string}> */
    public array $calls = [];

    public function portalLog(string $event, $patientId, string $comments, string $binds = '', string $success = '1'): void
    {
        $this->calls[] = [
            'event' => $event,
            'patientId' => $patientId,
            'comments' => $comments,
            'binds' => $binds,
            'success' => $success,
        ];
    }
}
