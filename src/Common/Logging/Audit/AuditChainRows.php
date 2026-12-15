<?php

/**
 * The queries the tamper report uses to walk the audit chain.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

use OpenEMR\Common\Database\QueryUtils;

/**
 * One row, or none, and a list of rows. The reader does not open the database itself.
 */
interface AuditChainRows
{
    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $params): ?array;

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function many(string $sql, array $params): array;
}

/**
 * The no-log queries. A logged read would append a link while the chain was checked.
 */
final class AuditChainDatabaseRows implements AuditChainRows
{
    public function one(string $sql, array $params): ?array
    {
        $row = QueryUtils::querySingleRow($sql, $params, false);

        return is_array($row) ? $row : null;
    }

    public function many(string $sql, array $params): array
    {
        $kept = [];
        foreach (QueryUtils::fetchRecordsNoLog($sql, $params) as $row) {
            if (is_array($row)) {
                $kept[] = $row;
            }
        }

        return $kept;
    }
}
