<?php

/**
 * Tests CacheClaimStore's claims through a PSR-16 cache.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Cache;

use OpenEMR\Services\Cache\CacheClaimStore;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

final class CacheClaimStoreTest extends TestCase
{
    public function testOnlyTheFirstClaimSucceeds(): void
    {
        $store = new CacheClaimStore(new Psr16Cache(new ArrayAdapter()));

        self::assertTrue($store->claim('refresh', 60));
        self::assertFalse($store->claim('refresh', 60));
    }

    public function testKeysAreClaimedIndependently(): void
    {
        $store = new CacheClaimStore(new Psr16Cache(new ArrayAdapter()));

        self::assertTrue($store->claim('refresh-a', 60));
        self::assertTrue($store->claim('refresh-b', 60));
    }

    public function testRecordsTheClaimWithItsTtl(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('has')->willReturn(false);
        $cache->expects($this->once())->method('set')->with('refresh', true, 60)->willReturn(true);

        self::assertTrue((new CacheClaimStore($cache))->claim('refresh', 60));
    }

    public function testAClaimTheCacheCannotRecordFails(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('has')->willReturn(false);
        $cache->method('set')->willReturn(false);

        self::assertFalse((new CacheClaimStore($cache))->claim('refresh', 60));
    }
}
