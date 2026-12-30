<?php

/**
 * Keeps the upgrade lock in the site's upgrade_lock table, on the same
 * connection the upgrade's statements run on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Utils;

use OpenEMR\Common\Database\QueryUtils;

final class DatabaseUpgradeLockStore implements UpgradeLockStore
{
    public function createTable(): void
    {
        // Keep in step with sql/database.sql and the upgrade file that adds it.
        // The MYSQL label keeps sqruff off this DDL: it can't wrap the long
        // COMMENT strings.
        QueryUtils::sqlStatementThrowException(
            <<<'MYSQL'
            CREATE TABLE IF NOT EXISTS `upgrade_lock` (
              `id` tinyint(4) NOT NULL DEFAULT 1 COMMENT 'always 1: the table holds one row while an upgrade runs',
              `connection_id` bigint(20) unsigned NOT NULL COMMENT 'CONNECTION_ID() of the database connection the running upgrade uses',
              `holder` varchar(64) NOT NULL COMMENT 'the page or command running the upgrade',
              `acquired_at` datetime NOT NULL COMMENT 'when the upgrade took the lock, in UTC',
              PRIMARY KEY (`id`)
            ) ENGINE=InnoDB COMMENT='Held by the running upgrade, so a second run for the site does not start'
            MYSQL,
            noLog: true,
        );
    }

    public function connectionId(): int
    {
        return $this->int(QueryUtils::fetchRecordsNoLog('SELECT CONNECTION_ID() AS `id`')[0]['id'] ?? null);
    }

    public function insert(int $connectionId, string $holder): bool
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT IGNORE INTO `upgrade_lock` (`id`, `connection_id`, `holder`, `acquired_at`) VALUES (1, ?, ?, UTC_TIMESTAMP())',
            [$connectionId, $holder],
            noLog: true,
        );
        return QueryUtils::affectedRows() === 1;
    }

    public function holder(): ?int
    {
        $rows = QueryUtils::fetchRecordsNoLog('SELECT `connection_id` FROM `upgrade_lock` WHERE `id` = 1');
        return $rows === [] ? null : $this->int($rows[0]['connection_id'] ?? null);
    }

    public function isRunning(int $connectionId): bool
    {
        // A server restart reuses connection ids, so a lock taken before the
        // server started belongs to a connection that is gone. The site's
        // database user sees its own connections in the process list, and
        // every upgrade page connects as that user.
        //
        // Read the clock before the uptime, so the estimated start can only
        // fall early, and allow two seconds for both values and acquired_at
        // being whole seconds. Erring early keeps a live holder's lock.
        $now = QueryUtils::fetchRecordsNoLog('SELECT UTC_TIMESTAMP() AS `now`')[0]['now'] ?? null;
        $uptime = QueryUtils::fetchRecordsNoLog(
            <<<'MYSQL'
            SHOW GLOBAL STATUS LIKE 'Uptime'
            MYSQL,
        )[0]['Value'] ?? null;
        if (!is_string($now)) {
            throw new \UnexpectedValueException('Expected the server time from the database');
        }
        $rows = QueryUtils::fetchRecordsNoLog(
            <<<'SQL'
            SELECT 1 AS `running`
            FROM `upgrade_lock` AS `l`
            INNER JOIN
                `information_schema`.`PROCESSLIST` AS `p`
                ON `l`.`connection_id` = `p`.`ID`
            WHERE
                `l`.`id` = 1
                AND `l`.`connection_id` = ?
                AND `l`.`acquired_at` >= CAST(? AS DATETIME) - INTERVAL ? SECOND
            SQL,
            [$connectionId, $now, $this->int($uptime) + 2],
        );
        return $rows !== [];
    }

    public function takeOver(int $from, int $to, string $holder): bool
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `upgrade_lock` SET `connection_id` = ?, `holder` = ?, `acquired_at` = UTC_TIMESTAMP() WHERE `id` = 1 AND `connection_id` = ?',
            [$to, $holder, $from],
            noLog: true,
        );
        return QueryUtils::affectedRows() === 1;
    }

    public function delete(int $connectionId): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `upgrade_lock` WHERE `connection_id` = ?',
            [$connectionId],
            noLog: true,
        );
    }

    /**
     * @throws \UnexpectedValueException when the database returns something other than a whole number
     */
    private function int(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }
        throw new \UnexpectedValueException('Expected a whole number from the database');
    }
}
