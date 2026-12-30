<?php

/**
 * Keeps two upgrade runs for one site from overlapping. The lock is a row in
 * the site's own database naming the connection that holds it, so it ends
 * when that connection does and needs no expiry time.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Utils;

final class UpgradeLock
{
    /**
     * Each retry follows another run's release or takeover, so a few are
     * plenty.
     */
    private const ATTEMPTS = 3;

    private ?int $heldBy = null;

    public function __construct(
        private readonly UpgradeLockStore $store,
    ) {
    }

    public static function forSiteDatabase(): self
    {
        return new self(new DatabaseUpgradeLockStore());
    }

    /**
     * @param string $holder what is running, recorded for whoever finds the lock taken
     * @return bool whether this run holds the lock; false while another run does
     */
    public function acquire(string $holder): bool
    {
        $this->store->createTable();
        $self = $this->store->connectionId();
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            if ($this->store->insert($self, $holder)) {
                $this->heldBy = $self;
                return true;
            }
            $current = $this->store->holder();
            if ($current === null) {
                // The holder released between the insert and the read.
                continue;
            }
            if ($current === $self) {
                $this->heldBy = $self;
                return true;
            }
            if ($this->store->isRunning($current)) {
                return false;
            }
            // The holder's connection ended without releasing the lock.
            if ($this->store->takeOver($current, $self, $holder)) {
                $this->heldBy = $self;
                return true;
            }
        }
        return false;
    }

    /**
     * Whether another run holds the lock now, so a page can say so instead of
     * offering to start one. A run still has to acquire() before it starts.
     */
    public function heldByAnotherRun(): bool
    {
        $this->store->createTable();
        $current = $this->store->holder();
        return $current !== null
            && $current !== $this->store->connectionId()
            && $this->store->isRunning($current);
    }

    public function release(): void
    {
        if ($this->heldBy === null) {
            return;
        }
        $this->store->delete($this->heldBy);
        $this->heldBy = null;
    }
}
