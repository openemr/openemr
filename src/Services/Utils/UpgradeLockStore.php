<?php

/**
 * The lock row reads and writes UpgradeLock makes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Utils;

interface UpgradeLockStore
{
    /**
     * Creates the lock table on a database whose upgrade files have not
     * added it yet.
     */
    public function createTable(): void;

    /**
     * The database connection the upgrade runs on.
     */
    public function connectionId(): int;

    /**
     * @return bool whether the row was inserted; false when another holder has it
     */
    public function insert(int $connectionId, string $holder): bool;

    /**
     * @return ?int the holder's connection, or null when no one holds the lock
     */
    public function holder(): ?int;

    /**
     * Whether the connection that took the lock is still open.
     */
    public function isRunning(int $connectionId): bool;

    /**
     * @return bool whether the row still named $from and now names $to
     */
    public function takeOver(int $from, int $to, string $holder): bool;

    public function delete(int $connectionId): void;
}
