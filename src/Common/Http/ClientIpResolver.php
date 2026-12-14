<?php

/**
 * Resolve the client IP address that per-IP login throttles key on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * Honors X-Forwarded-For only when REMOTE_ADDR is a trusted proxy, using
 * Symfony's trusted-proxy handling: the chain is read right to left and
 * the first address that is not a trusted proxy is the client. With no
 * trusted proxies configured, the client is REMOTE_ADDR.
 */
final readonly class ClientIpResolver
{
    /** @var list<string> */
    private array $trustedProxies;

    /**
     * @param string $trustedProxies Comma-separated IPs or CIDR ranges. Symfony's PRIVATE_SUBNETS keyword is accepted.
     */
    public function __construct(string $trustedProxies)
    {
        $this->trustedProxies = array_values(array_filter(
            array_map(trim(...), explode(',', $trustedProxies)),
            static fn(string $entry): bool => $entry !== '',
        ));
    }

    public function resolve(string $remoteAddr, string $forwardedFor): string
    {
        if ($remoteAddr === '' || $this->trustedProxies === []) {
            return $remoteAddr;
        }

        $server = ['REMOTE_ADDR' => $remoteAddr];
        if ($forwardedFor !== '') {
            $server['HTTP_X_FORWARDED_FOR'] = $forwardedFor;
        }
        $request = new Request(server: $server);

        // Symfony keeps the trusted-proxy list in static state. Restore the
        // previous list so no other Request in this process starts trusting
        // forwarded headers as a side effect.
        $previousProxies = Request::getTrustedProxies();
        $previousHeaderSet = Request::getTrustedHeaderSet();
        Request::setTrustedProxies($this->trustedProxies, Request::HEADER_X_FORWARDED_FOR);
        try {
            $clientIp = $request->getClientIp();
        } finally {
            self::restoreTrustedProxies($previousProxies, $previousHeaderSet);
        }

        return $clientIp ?? $remoteAddr;
    }

    /**
     * @param array<string> $proxies
     */
    private static function restoreTrustedProxies(array $proxies, int $headerSet): void
    {
        if ($headerSet >= 0 && $headerSet <= 63) {
            Request::setTrustedProxies($proxies, $headerSet);
            return;
        }
        // setTrustedProxies() rejects Symfony's "never configured" value (-1).
        // An empty list with no trusted headers trusts nothing, just the same.
        Request::setTrustedProxies([], 0);
    }
}
