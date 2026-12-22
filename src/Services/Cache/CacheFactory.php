<?php

/**
 * Builds the application's PSR-16 cache.
 *
 * Callers depend on CacheInterface and never on a backend, so a deployment can
 * swap in Redis or Memcached with ServiceContainer::override() without touching them.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Cache;

use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

final class CacheFactory
{
    /**
     * Build the cache for one site.
     *
     * Uses APCu when it is enabled for this process, which covers web requests
     * on the official images. Otherwise, as on the CLI (where APCu is off
     * unless apc.enable_cli is set) or on hosts without APCu, it falls back to
     * an in-memory cache that lasts for the current request. Neither
     * backend touches the filesystem.
     *
     * @param string $siteDir Absolute path of the site directory, unique per install and site.
     */
    public static function forSite(string $siteDir): Psr16Cache
    {
        return new Psr16Cache(self::adapterForSite($siteDir, self::apcuEnabled()));
    }

    /**
     * ApcuAdapter::isSupported() only checks apc.enabled, which is true on the
     * CLI even when apc.enable_cli is off. There every APCu write is a silent
     * no-op, so the cache would never hold anything. apcu_enabled() answers
     * for the current process.
     */
    private static function apcuEnabled(): bool
    {
        return ApcuAdapter::isSupported() && apcu_enabled();
    }

    /**
     * @param bool $apcuSupported Whether APCu is enabled in this process.
     */
    public static function adapterForSite(string $siteDir, bool $apcuSupported): AdapterInterface
    {
        if ($apcuSupported) {
            return new ApcuAdapter(self::namespaceFor($siteDir));
        }
        return new ArrayAdapter();
    }

    /**
     * Build the claim store for one site: APCu's atomic add when APCu is enabled for this
     * process, or else claims kept in $siteCache, which forSite() then builds per request.
     */
    public static function claimStoreForSite(string $siteDir, CacheInterface $siteCache): ClaimStoreInterface
    {
        return self::claimStore($siteDir, $siteCache, self::apcuEnabled());
    }

    /**
     * @param bool $apcuSupported Whether APCu is enabled in this process.
     */
    public static function claimStore(string $siteDir, CacheInterface $siteCache, bool $apcuSupported): ClaimStoreInterface
    {
        if ($apcuSupported) {
            // forSite()'s ApcuAdapter keys start with the namespace and a colon, so this prefix can't collide.
            return new ApcuClaimStore(self::namespaceFor($siteDir) . '.claim:');
        }
        return new CacheClaimStore($siteCache);
    }

    /**
     * Every site and install served by one PHP-FPM pool shares APCu, so each
     * site's entries live under a namespace derived from its directory.
     *
     * @return non-empty-string
     */
    public static function namespaceFor(string $siteDir): string
    {
        return 'openemr.' . hash('xxh128', $siteDir);
    }
}
