<?php

/**
 * Writes import events to OpenEMR's audit log under the ehi-import event.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Access;

use OpenEMR\Common\Logging\EventAuditLogger;

final readonly class EventAuditImportLog implements ImportAuditLog
{
    private const EVENT = 'ehi-import';

    public function record(string $username, string $comment): void
    {
        EventAuditLogger::getInstance()->newEvent(self::EVENT, $username, 'Default', 1, $comment);
    }
}
