<?php

/**
 * SsrfSafeUrlValidator that answers DNS lookups from fixed lists, so tests never touch the network.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use OpenEMR\Common\Http\SsrfSafeUrlValidator;

final class FixedDnsUrlValidator extends SsrfSafeUrlValidator
{
    /**
     * @param list<string> $allowedSchemes
     * @param list<string> $ipv4
     * @param list<string> $ipv6
     */
    public function __construct(array $allowedSchemes, private readonly array $ipv4, private readonly array $ipv6)
    {
        parent::__construct($allowedSchemes);
    }

    protected function resolveIpv4(string $host): array
    {
        return $this->ipv4;
    }

    protected function resolveIpv6(string $host): array
    {
        return $this->ipv6;
    }
}
