<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Key;

interface SiteSigningKeyProviderInterface
{
    /**
     * Site signing key, or null when none is configured (fail-open: skip signing).
     */
    public function getSiteKey(): ?SigningKeyMaterial;
}
