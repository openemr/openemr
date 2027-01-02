<?php

/**
 * Creates missing storage columns for layout fields.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Micky Tomar <53561753+shwetanktomar@users.noreply.github.com>
 * @copyright Copyright (c) 2026 Micky Tomar
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Layouts;

use Composer\Pcre\Preg;
use InvalidArgumentException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class LayoutColumnManager
{
    public function __construct(
        private string $databaseName,
        private SessionInterface $session,
        private EventAuditLogger $auditLogger,
    ) {
    }

    public function ensureExists(string $tableName, string $fieldId): void
    {
        $column = QueryUtils::querySingleRow(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$this->databaseName, $tableName, $fieldId]
        );
        if ($column !== false) {
            return;
        }

        if (Preg::match('/\A[a-zA-Z0-9_]+\z/', $fieldId) !== 1) {
            throw new InvalidArgumentException('Invalid layout field ID');
        }
        $table = QueryUtils::escapeTableName($tableName);
        QueryUtils::sqlStatementThrowException("ALTER TABLE $table ADD `$fieldId` TEXT");
        $this->auditLogger->newEvent(
            'alter_table',
            $this->session->get('authUser'),
            $this->session->get('authProvider'),
            1,
            "$tableName ADD $fieldId"
        );
    }
}
