<?php

/**
 * Claims keys through a PSR-16 cache, for a cache no other process shares.
 *
 * PSR-16 has no atomic add, so a claim is a has() then a set(). Two processes sharing the
 * cache can both get true between those calls; use ApcuClaimStore, or a backend's own
 * atomic add, when the cache is shared.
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

final readonly class CacheClaimStore implements ClaimStoreInterface
{
    public function __construct(private CacheInterface $cache)
    {
    }

    /**
     * @throws \Psr\SimpleCache\InvalidArgumentException When the cache rejects the key.
     */
    public function claim(string $key, int $ttlSeconds): bool
    {
        if ($this->cache->has($key)) {
            return false;
        }
        return $this->cache->set($key, true, $ttlSeconds);
    }
}
