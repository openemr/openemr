<?php

/**
 * Hands a key to one caller at a time, for rate limits that must hold across workers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Cache;

interface ClaimStoreInterface
{
    /**
     * Claim $key for $ttlSeconds. Exactly one caller gets true until the claim expires; the
     * rest get false, as does a caller whose claim the store could not record.
     *
     * A store may throw when its backend fails; treat that as no claim.
     *
     * @param positive-int $ttlSeconds
     */
    public function claim(string $key, int $ttlSeconds): bool;
}
