<?php

/**
 * Claims keys with apcu_add(), which is atomic across every worker sharing the APCu segment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Cache;

final readonly class ApcuClaimStore implements ClaimStoreInterface
{
    /**
     * @param non-empty-string $prefix Prepended to every key, so sites sharing APCu keep their claims apart.
     */
    public function __construct(private string $prefix)
    {
    }

    public function claim(string $key, int $ttlSeconds): bool
    {
        return apcu_add($this->prefix . $key, true, $ttlSeconds) === true;
    }
}
