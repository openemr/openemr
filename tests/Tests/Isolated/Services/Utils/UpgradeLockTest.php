<?php

/**
 * Isolated tests for UpgradeLock.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Utils;

use OpenEMR\Services\Utils\UpgradeLock;
use PHPUnit\Framework\TestCase;

final class UpgradeLockTest extends TestCase
{
    private const SELF = 41;

    private const OTHER = 17;

    private FakeUpgradeLockStore $store;

    private UpgradeLock $lock;

    protected function setUp(): void
    {
        $this->store = new FakeUpgradeLockStore(self::SELF);
        $this->lock = new UpgradeLock($this->store);
    }

    public function testAFreeLockIsTaken(): void
    {
        $this->assertTrue($this->lock->acquire('sql_upgrade.php'));

        $this->assertTrue($this->store->tableCreated, 'the table is created before the row is written');
        $this->assertSame(['connectionId' => self::SELF, 'holder' => 'sql_upgrade.php'], $this->store->row);
    }

    public function testALockHeldByARunningConnectionIsRefused(): void
    {
        $this->store->row = ['connectionId' => self::OTHER, 'holder' => 'sql_patch.php'];
        $this->store->runningConnections[] = self::OTHER;

        $this->assertFalse($this->lock->acquire('sql_upgrade.php'));

        $this->assertSame(['connectionId' => self::OTHER, 'holder' => 'sql_patch.php'], $this->store->row);
    }

    public function testALockLeftByAClosedConnectionIsTakenOver(): void
    {
        $this->store->row = ['connectionId' => self::OTHER, 'holder' => 'sql_patch.php'];

        $this->assertTrue($this->lock->acquire('sql_upgrade.php'));

        $this->assertSame(['connectionId' => self::SELF, 'holder' => 'sql_upgrade.php'], $this->store->row);
    }

    public function testALockThisConnectionHoldsIsKept(): void
    {
        $this->store->row = ['connectionId' => self::SELF, 'holder' => 'sql_upgrade.php'];

        $this->assertTrue($this->lock->acquire('acl_upgrade.php'));

        $this->assertSame(['connectionId' => self::SELF, 'holder' => 'sql_upgrade.php'], $this->store->row);
    }

    public function testALockReleasedBeforeItsHolderIsReadIsTaken(): void
    {
        $this->store->row = ['connectionId' => self::OTHER, 'holder' => 'sql_patch.php'];
        $this->store->runningConnections[] = self::OTHER;
        $this->store->afterRefusedInsert = static function (FakeUpgradeLockStore $store): void {
            $store->afterRefusedInsert = null;
            $store->row = null;
        };

        $this->assertTrue($this->lock->acquire('sql_upgrade.php'));

        $this->assertSame(['connectionId' => self::SELF, 'holder' => 'sql_upgrade.php'], $this->store->row);
    }

    public function testATakeoverAnotherRunWinsIsRefused(): void
    {
        $winner = 99;
        $this->store->row = ['connectionId' => self::OTHER, 'holder' => 'sql_patch.php'];
        $this->store->beforeTakeOver = static function (FakeUpgradeLockStore $store) use ($winner): void {
            $store->beforeTakeOver = null;
            $store->row = ['connectionId' => $winner, 'holder' => 'acl_upgrade.php'];
            $store->runningConnections[] = $winner;
        };

        $this->assertFalse($this->lock->acquire('sql_upgrade.php'));

        $this->assertSame(['connectionId' => $winner, 'holder' => 'acl_upgrade.php'], $this->store->row);
    }

    public function testALockThatKeepsChangingHandsIsRefusedAfterAFewTries(): void
    {
        $this->store->row = ['connectionId' => self::OTHER, 'holder' => 'sql_patch.php'];
        $takeovers = 0;
        $this->store->beforeTakeOver = static function (FakeUpgradeLockStore $store) use (&$takeovers): void {
            $takeovers++;
            $store->row = ['connectionId' => self::OTHER + $takeovers, 'holder' => 'sql_patch.php'];
        };

        $this->assertFalse($this->lock->acquire('sql_upgrade.php'));
        $this->assertSame(3, $takeovers);
    }

    public function testAFreeLockIsNotHeldByAnotherRun(): void
    {
        $this->assertFalse($this->lock->heldByAnotherRun());
        $this->assertNull($this->store->row, 'checking takes nothing');
    }

    public function testALockHeldByARunningConnectionIsHeldByAnotherRun(): void
    {
        $this->store->row = ['connectionId' => self::OTHER, 'holder' => 'sql_patch.php'];
        $this->store->runningConnections[] = self::OTHER;

        $this->assertTrue($this->lock->heldByAnotherRun());
    }

    public function testALockLeftByAClosedConnectionIsNotHeldByAnotherRun(): void
    {
        $this->store->row = ['connectionId' => self::OTHER, 'holder' => 'sql_patch.php'];

        $this->assertFalse($this->lock->heldByAnotherRun());
        $this->assertSame(['connectionId' => self::OTHER, 'holder' => 'sql_patch.php'], $this->store->row, 'checking takes nothing over');
    }

    public function testALockThisConnectionHoldsIsNotHeldByAnotherRun(): void
    {
        $this->store->row = ['connectionId' => self::SELF, 'holder' => 'sql_upgrade.php'];

        $this->assertFalse($this->lock->heldByAnotherRun());
    }

    public function testReleaseDeletesTheRowThisRunHolds(): void
    {
        $this->lock->acquire('sql_upgrade.php');

        $this->lock->release();

        $this->assertNull($this->store->row);
    }

    public function testReleaseLeavesAnotherRunsLockInPlace(): void
    {
        $this->store->row = ['connectionId' => self::OTHER, 'holder' => 'sql_patch.php'];
        $this->store->runningConnections[] = self::OTHER;
        $this->lock->acquire('sql_upgrade.php');

        $this->lock->release();

        $this->assertSame(['connectionId' => self::OTHER, 'holder' => 'sql_patch.php'], $this->store->row);
    }

    public function testASecondReleaseDoesNothing(): void
    {
        $this->lock->acquire('sql_upgrade.php');
        $this->lock->release();
        $this->store->row = ['connectionId' => self::SELF, 'holder' => 'sql_patch.php'];

        $this->lock->release();

        $this->assertSame(['connectionId' => self::SELF, 'holder' => 'sql_patch.php'], $this->store->row);
    }
}
