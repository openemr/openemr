<?php

/**
 * NamedTaskSettingsLock takes and lets go of a database named lock for this site's database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Task;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Task\NamedTaskSettingsLock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NamedTaskSettingsLockTest extends TestCase
{
    /** Held by this connection once taken, free again once let go; the name is the site's database's. */
    #[Test]
    public function theLockIsHeldUntilLetGo(): void
    {
        $lock = new NamedTaskSettingsLock();

        self::assertTrue($lock->acquire(0));
        try {
            self::assertSame($this->connection(), $this->holder(), 'held by this connection');
        } finally {
            $lock->release();
        }
        self::assertNull($this->holder(), 'free once let go');
    }

    /** The connection holding the lock, or null when it is free. */
    private function holder(): ?string
    {
        $holder = QueryUtils::fetchSingleValue("SELECT IS_USED_LOCK(CONCAT(DATABASE(), ':openemr-task-settings')) AS holder", 'holder');
        return is_scalar($holder) ? (string)$holder : null;
    }

    /** This connection's id. */
    private function connection(): string
    {
        $id = QueryUtils::fetchSingleValue('SELECT CONNECTION_ID() AS id', 'id');
        return is_scalar($id) ? (string)$id : '';
    }
}
