<?php

/**
 * An UpgradeLockStore whose lock row and open connections the test sets.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Utils;

use OpenEMR\Services\Utils\UpgradeLockStore;

final class FakeUpgradeLockStore implements UpgradeLockStore
{
    public bool $tableCreated = false;

    /** @var ?array{connectionId: int, holder: string} */
    public ?array $row = null;

    /** @var list<int> */
    public array $runningConnections = [];

    /**
     * Runs after a refused insert, before the holder is read, as another
     * run's work would.
     *
     * @var ?\Closure(self): void
     */
    public ?\Closure $afterRefusedInsert = null;

    /**
     * Runs just before a takeover, as another run's takeover would.
     *
     * @var ?\Closure(self): void
     */
    public ?\Closure $beforeTakeOver = null;

    public function __construct(
        public int $connection,
    ) {
        $this->runningConnections[] = $connection;
    }

    public function createTable(): void
    {
        $this->tableCreated = true;
    }

    public function connectionId(): int
    {
        return $this->connection;
    }

    public function insert(int $connectionId, string $holder): bool
    {
        if ($this->row === null) {
            $this->row = ['connectionId' => $connectionId, 'holder' => $holder];
            return true;
        }
        if ($this->afterRefusedInsert !== null) {
            ($this->afterRefusedInsert)($this);
        }
        return false;
    }

    public function holder(): ?int
    {
        return $this->row['connectionId'] ?? null;
    }

    public function isRunning(int $connectionId): bool
    {
        return in_array($connectionId, $this->runningConnections, true);
    }

    public function takeOver(int $from, int $to, string $holder): bool
    {
        if ($this->beforeTakeOver !== null) {
            ($this->beforeTakeOver)($this);
        }
        if ($this->row === null || $this->row['connectionId'] !== $from) {
            return false;
        }
        $this->row = ['connectionId' => $to, 'holder' => $holder];
        return true;
    }

    public function delete(int $connectionId): void
    {
        if ($this->row !== null && $this->row['connectionId'] === $connectionId) {
            $this->row = null;
        }
    }
}
