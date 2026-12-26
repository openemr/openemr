<?php

/**
 * Runs the upgrade lock's queries against the database server.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Utils;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\Utils\DatabaseUpgradeLockStore;
use PHPUnit\Framework\TestCase;

final class DatabaseUpgradeLockStoreTest extends TestCase
{
    /** No server hands out a connection id this large in a test run. */
    private const GONE = 4000000000;

    private DatabaseUpgradeLockStore $store;

    private int $self;

    protected function setUp(): void
    {
        $this->store = new DatabaseUpgradeLockStore();
        $this->store->createTable();
        QueryUtils::sqlStatementThrowException('DELETE FROM `upgrade_lock`');
        $this->self = $this->store->connectionId();
    }

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `upgrade_lock`');
    }

    public function testCreateTableKeepsAnExistingTable(): void
    {
        $this->store->insert($this->self, 'test');

        $this->store->createTable();

        $this->assertSame($this->self, $this->store->holder());
    }

    public function testOnlyTheFirstInsertTakesTheLock(): void
    {
        $this->assertNull($this->store->holder());

        $this->assertTrue($this->store->insert($this->self, 'test'));
        $this->assertFalse($this->store->insert(self::GONE, 'test'));

        $this->assertSame($this->self, $this->store->holder());
    }

    public function testThisConnectionIsRunning(): void
    {
        $this->store->insert($this->self, 'test');

        $this->assertTrue($this->store->isRunning($this->self));
    }

    public function testAClosedConnectionIsNotRunning(): void
    {
        $this->store->insert(self::GONE, 'test');

        $this->assertFalse($this->store->isRunning(self::GONE));
    }

    public function testALockTakenBeforeTheServerStartedIsNotRunning(): void
    {
        $this->store->insert($this->self, 'test');
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE `upgrade_lock` SET `acquired_at` = '2000-01-01 00:00:00'
            SQL,
        );

        $this->assertFalse($this->store->isRunning($this->self));
    }

    public function testALockTakenAsTheServerStartedIsRunning(): void
    {
        $this->store->insert($this->self, 'test');
        $uptime = QueryUtils::fetchRecordsNoLog(
            <<<'MYSQL'
            SHOW GLOBAL STATUS LIKE 'Uptime'
            MYSQL,
        )[0]['Value'] ?? null;
        $this->assertIsString($uptime);
        QueryUtils::sqlStatementThrowException(
            'UPDATE `upgrade_lock` SET `acquired_at` = UTC_TIMESTAMP() - INTERVAL ? SECOND',
            [(int) $uptime],
        );

        $this->assertTrue($this->store->isRunning($this->self));
    }

    public function testTakeOverNeedsTheHolderItReplaces(): void
    {
        $this->store->insert(self::GONE, 'test');

        $this->assertFalse($this->store->takeOver(self::GONE + 1, $this->self, 'test'));
        $this->assertTrue($this->store->takeOver(self::GONE, $this->self, 'test'));

        $this->assertSame($this->self, $this->store->holder());
    }

    public function testDeleteRemovesOnlyTheNamedHoldersRow(): void
    {
        $this->store->insert($this->self, 'test');

        $this->store->delete(self::GONE);
        $this->assertSame($this->self, $this->store->holder());

        $this->store->delete($this->self);
        $this->assertNull($this->store->holder());
    }
}
