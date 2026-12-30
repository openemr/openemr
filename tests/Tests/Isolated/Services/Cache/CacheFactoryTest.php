<?php

/**
 * Tests CacheFactory's backend choice and per-site namespaces.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Cache;

use OpenEMR\Services\Cache\ApcuClaimStore;
use OpenEMR\Services\Cache\CacheClaimStore;
use OpenEMR\Services\Cache\CacheFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\Psr16Cache;

final class CacheFactoryTest extends TestCase
{
    public function testFallsBackToInMemoryCacheWithoutApcu(): void
    {
        self::assertInstanceOf(ArrayAdapter::class, CacheFactory::adapterForSite('/var/www/openemr/sites/default', false));
    }

    public function testUsesApcuWhenEnabled(): void
    {
        if (!ApcuAdapter::isSupported()) {
            self::markTestSkipped('APCu extension is not loaded or apc.enabled is off.');
        }

        self::assertInstanceOf(ApcuAdapter::class, CacheFactory::adapterForSite('/var/www/openemr/sites/default', true));
    }

    public function testCacheRoundTripsValues(): void
    {
        $cache = CacheFactory::forSite('/var/www/openemr/sites/default');

        $cache->set('example_key', '{"keys":[]}', 60);

        self::assertSame('{"keys":[]}', $cache->get('example_key'));
    }

    public function testClaimsGoThroughTheSiteCacheWithoutApcu(): void
    {
        $siteCache = new Psr16Cache(new ArrayAdapter());
        $store = CacheFactory::claimStore('/var/www/openemr/sites/default', $siteCache, false);

        self::assertInstanceOf(CacheClaimStore::class, $store);
        self::assertTrue($store->claim('example_key', 60));
        self::assertTrue($siteCache->has('example_key'));
    }

    public function testClaimsUseApcuWhenEnabled(): void
    {
        $store = CacheFactory::claimStore('/var/www/openemr/sites/default', new Psr16Cache(new ArrayAdapter()), true);

        self::assertInstanceOf(ApcuClaimStore::class, $store);
    }

    public function testClaimStoreForSiteMatchesThisProcess(): void
    {
        $store = CacheFactory::claimStoreForSite('/var/www/openemr/sites/default', new Psr16Cache(new ArrayAdapter()));

        $expected = function_exists('apcu_enabled') && apcu_enabled() ? ApcuClaimStore::class : CacheClaimStore::class;
        self::assertInstanceOf($expected, $store);
    }

    public function testNamespaceIsStablePerSite(): void
    {
        self::assertSame(
            CacheFactory::namespaceFor('/var/www/openemr/sites/default'),
            CacheFactory::namespaceFor('/var/www/openemr/sites/default'),
        );
    }

    public function testSitesAndInstallsGetDistinctNamespaces(): void
    {
        $namespaces = [
            CacheFactory::namespaceFor('/var/www/openemr/sites/default'),
            CacheFactory::namespaceFor('/var/www/openemr/sites/clinic2'),
            CacheFactory::namespaceFor('/srv/other-install/sites/default'),
        ];

        self::assertCount(3, array_unique($namespaces));
    }

    public function testNamespaceIsAValidCacheKeyForSiteNamesWithReservedCharacters(): void
    {
        // Symfony rejects a namespace containing any of {}()/\@: at construction time.
        $namespace = CacheFactory::namespaceFor('/var/www/open{emr}/sites/a@b:c');

        self::assertSame($namespace, CacheItem::validateKey($namespace));
    }
}
