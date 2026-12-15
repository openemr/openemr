<?php

/**
 * The no-log queries the tamper report uses to walk the audit chain.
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
 * A logged read would append a link while the chain was checked.
 */
final class AuditChainDatabaseRows implements AuditChainRows
{
    public function one(string $sql, array $params): ?array
    {
        $row = QueryUtils::querySingleRow($sql, $params, false);
        if (!is_array($row)) {
            return null;
        }

        return self::stringKeys($row);
    }

    public function many(string $sql, array $params): array
    {
        $kept = [];
        foreach (QueryUtils::fetchRecordsNoLog($sql, $params) as $row) {
            $kept[] = self::stringKeys($row);
        }

        return $kept;
    }

    /**
     * @param array<mixed> $row
     * @return array<string, mixed>
     */
    private static function stringKeys(array $row): array
    {
        $shaped = [];
        foreach ($row as $column => $value) {
            if (!is_string($column)) {
                continue;
            }
            $shaped[$column] = $value;
        }

        return $shaped;
    }
}
