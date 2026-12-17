<?php

/**
 * Interface for GeoTelemetry implementations
 *
 * @package        OpenEMR
 * @link           https://www.open-emr.org
 * @author         Jerry Padgett <sjpadgett@gmail.com>
 * @copyright      Copyright (c) 2025 <sjpadgett@gmail.com>
 * @license        https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Telemetry;

interface GeoTelemetryInterface
{
    /**
     * Anonymize IP using SHA-256 hashing
     */
    public function anonymizeIp(string $ip): string;

    /**
     * Get geolocation data from IP using a lightweight external API
     */
    public function getGeoData(string $ip): array;

    /**
     * Get geolocation of the current server (public-facing IP)
     */
    public function getServerGeoData(): array;
}
