<?php

/**
 * Collects audit log entries for tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes;

use OpenEMR\Modules\EhiExporter\Import\Access\ImportAuditLog;

final class RecordingImportAuditLog implements ImportAuditLog
{
    /** @var list<array{string, string}> */
    public array $entries = [];

    public function record(string $username, string $comment): void
    {
        $this->entries[] = [$username, $comment];
    }
}
