<?php

/**
 * Builds the database-backed services the import commands share.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Command;

use Lcobucci\Clock\SystemClock;
use OpenEMR\Modules\EhiExporter\Import\Access\DatabaseImportSwitchStore;
use OpenEMR\Modules\EhiExporter\Import\Access\EventAuditImportLog;
use OpenEMR\Modules\EhiExporter\Import\Access\ImportAuditLog;
use OpenEMR\Modules\EhiExporter\Import\Access\ImportSwitch;

final class ImportServices
{
    public static function auditLog(): ImportAuditLog
    {
        return new EventAuditImportLog();
    }

    public static function importSwitch(): ImportSwitch
    {
        return new ImportSwitch(
            new DatabaseImportSwitchStore(),
            new SystemClock(new \DateTimeZone(date_default_timezone_get())),
            self::auditLog(),
        );
    }
}
