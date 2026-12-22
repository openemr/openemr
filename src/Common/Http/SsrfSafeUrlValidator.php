<?php

/**
 * SsrfSafeUrlValidator — allowlist-based validator for outbound URLs.
 *
 * Enforces a scheme allowlist (http/https by default) and rejects hosts that
 * point at loopback, private, link-local, or cloud-metadata endpoints. Includes
 * a DNS-resolution check so a public-looking hostname that resolves to a
 * private/metadata address is rejected as well.
 *
 * Designed as a shared building block for OAuth URL fields (jwks_uri today;
 * sector_identifier_uri, redirect_uris, request_uris, initiate_login_uri in
 * follow-up work) and any other outbound-HTTP acceptance path.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http;

use Symfony\Component\HttpFoundation\IpUtils;

class SsrfSafeUrlValidator
{
    public const REASON_EMPTY = 'url is empty';
    public const REASON_MALFORMED = 'url is malformed';
    public const REASON_MISSING_SCHEME = 'url is missing a scheme';
    public const REASON_MISSING_HOST = 'url is missing a host';
    public const REASON_DISALLOWED_SCHEME = 'url scheme is not on the allowlist';
    public const REASON_USERINFO = 'url contains userinfo which is not permitted';
    public const REASON_LOOPBACK = 'url host is a loopback address';
    public const REASON_PRIVATE_NETWORK = 'url host is a private-network address';
    public const REASON_LINK_LOCAL = 'url host is a link-local address';
    public const REASON_CLOUD_METADATA = 'url host is a cloud metadata endpoint';
    public const REASON_RESERVED = 'url host is a reserved address';
    public const REASON_DNS_UNRESOLVABLE = 'url host does not resolve to any address';
    public const REASON_DNS_UNSAFE = 'url host resolves to a non-public address';

    /**
     * Cloud metadata service hostnames (lowercased, no scheme, no port).
     * Kept as a class constant so tests and future integrations can reference
     * the same set — every new cloud provider metadata endpoint needs to be
     * added here (and to CLOUD_METADATA_IPS when applicable).
     *
     * @var list<string>
     */
    private const CLOUD_METADATA_HOSTNAMES = [
        'metadata.google.internal',
        'metadata.goog',
        'metadata.azure.com',
        'metadata',
    ];

    /**
     * Cloud metadata service IPv4 literals. Any hostname that resolves to one
     * of these addresses is also rejected via the DNS-resolution check. Matched
     * with `IpUtils::checkIp`, so bare literals (implicit /32) and CIDR blocks
     * can coexist here if a provider ever publishes a range.
     *
     * @var list<string>
     */
    private const CLOUD_METADATA_IPS = [
        '169.254.169.254', // AWS, GCP, Azure, DigitalOcean, Oracle, OpenStack
        '100.100.100.200', // Alibaba Cloud
    ];

    /**
     * CIDR ranges per audit-reason category. Each list is matched with
     * `IpUtils::checkIp`, which handles v4 and v6 in one call and skips any
     * entry whose family does not match the address under test.
     *
     * @var list<string>
     */
    private const LOOPBACK_RANGES = [
        '127.0.0.0/8', // IPv4 loopback
        '0.0.0.0/8',   // IPv4 unspecified (many stacks route to loopback)
        '::1/128',     // IPv6 loopback
        '::/128',      // IPv6 unspecified
    ];

    /** @var list<string> */
    private const LINK_LOCAL_RANGES = [
        '169.254.0.0/16', // IPv4 link-local (covers 169.254.169.254 too, but
                          // CLOUD_METADATA_IPS is checked first for clearer audit reason)
        'fe80::/10',      // IPv6 link-local
    ];

    /** @var list<string> */
    private const PRIVATE_RANGES = [
        '10.0.0.0/8',     // RFC1918
        '172.16.0.0/12',  // RFC1918
        '192.168.0.0/16', // RFC1918
        'fc00::/7',       // IPv6 unique-local (ULA)
    ];

    /**
     * IPv6 transition prefixes that carry an IPv4 address the validator
     * cannot place, so the address under them is never classified.
     *
     * @var list<string>
     */
    private const IPV4_EMBEDDING_RANGES = [
        '64:ff9b:1::/48', // RFC 8215 local-use NAT64; the operator picks where the IPv4 sits
        '2002::/16',      // RFC 3056 6to4
        '2001::/32',      // RFC 4380 Teredo
    ];

    /** RFC 6052 well-known NAT64 prefix; the IPv4 address is the last 32 bits. */
    private const NAT64_WELL_KNOWN_RANGE = '64:ff9b::/96';

    /**
     * @param list<string> $allowedSchemes Lowercase scheme names.
     * @param bool $resolveDns When true, resolve the hostname and reject if any
     *   resolved address is unsafe. Set to false only in narrow contexts (unit
     *   tests, deployments where outbound DNS is intentionally scoped).
     */
    public function __construct(
        private readonly array $allowedSchemes = ['http', 'https'],
        private readonly bool $resolveDns = true,
    ) {
    }

    /**
     * Validate an outbound URL.
     *
     * @return string|null Null when the URL is safe to fetch; a descriptive
     *   reason string when the URL should be rejected. The reason is suitable
     *   for audit logging but should NOT be echoed verbatim to unauthenticated
     *   callers because it may indicate internal network topology.
     */
    public function validate(string $url): ?string
    {
        return $this->validateAndPin($url)['reason'];
    }

    /**
     * Validate the URL and, when accepted, return the resolved addresses so
     * the caller can bind the fetch to the same IP the validation was
     * performed against. The caller should hand these to their HTTP client
     * via CURLOPT_RESOLVE (or the transport equivalent) so the connect step
     * cannot see a different address than the check did.
     *
     * `ips` is empty on rejection AND on the IP-literal accept path (nothing
     * to pin against for a literal — the URL already names the address).
     * Callers pin only when it is non-empty.
     *
     * @return array{reason: string|null, host: string, port: int, scheme: string, ips: list<string>}
     */
    public function validateAndPin(string $url): array
    {
        $empty = ['reason' => null, 'host' => '', 'port' => 0, 'scheme' => '', 'ips' => []];

        $trimmed = trim($url);
        if ($trimmed === '') {
            return ['reason' => self::REASON_EMPTY] + $empty;
        }

        $parts = parse_url($trimmed);
        if ($parts === false) {
            return ['reason' => self::REASON_MALFORMED] + $empty;
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        if ($scheme === '') {
            return ['reason' => self::REASON_MISSING_SCHEME] + $empty;
        }
        if (!in_array($scheme, $this->allowedSchemes, true)) {
            return ['reason' => self::REASON_DISALLOWED_SCHEME] + $empty;
        }

        // Userinfo (`http://user:pass@host/`) obscures the effective host in
        // logs and is not needed for a JWKS endpoint. Reject to keep the sink
        // free of embedded credentials in URLs.
        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['reason' => self::REASON_USERINFO] + $empty;
        }

        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
        if ($host === '') {
            return ['reason' => self::REASON_MISSING_HOST] + $empty;
        }

        // Strip IPv6 brackets before ip literal checks.
        $bareHost = $host;
        if (str_starts_with($bareHost, '[') && str_ends_with($bareHost, ']')) {
            $bareHost = substr($bareHost, 1, -1);
        }

        $literalReason = $this->classifyLiteral($bareHost);
        if ($literalReason !== null) {
            return ['reason' => $literalReason] + $empty;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $pinnedIps = [];

        // Not an IP literal — a hostname. If the caller opted in, resolve it
        // and re-check each resolved address so a public-looking name that
        // points into RFC1918 or the metadata service is rejected. On accept
        // we also carry the resolved IPs out so the fetch can be pinned.
        if (!$this->isIpLiteral($bareHost)) {
            if ($this->resolveDns) {
                $ipv4 = $this->resolveIpv4($bareHost);
                $ipv6 = $this->resolveIpv6($bareHost);

                if ($ipv4 === [] && $ipv6 === []) {
                    return ['reason' => self::REASON_DNS_UNRESOLVABLE] + $empty;
                }

                foreach ($ipv4 as $ip) {
                    if ($this->classifyIp($ip) !== null) {
                        return ['reason' => self::REASON_DNS_UNSAFE] + $empty;
                    }
                }
                foreach ($ipv6 as $ip) {
                    if ($this->classifyIp($ip) !== null) {
                        return ['reason' => self::REASON_DNS_UNSAFE] + $empty;
                    }
                }

                $pinnedIps = array_merge($ipv4, $ipv6);
            }
        }

        return [
            'reason' => null,
            'host' => $bareHost,
            'port' => $port,
            'scheme' => $scheme,
            'ips' => $pinnedIps,
        ];
    }

    /**
     * Classify a bare host string. Returns a reason if the host itself (as a
     * literal name or IP) is on the rejection list; null otherwise. Does NOT
     * perform DNS resolution.
     */
    private function classifyLiteral(string $bareHost): ?string
    {
        if (in_array($bareHost, self::CLOUD_METADATA_HOSTNAMES, true)) {
            return self::REASON_CLOUD_METADATA;
        }

        // Explicit loopback name check — `localhost` never resolves through
        // DNS on many hosts and would otherwise slip past the resolver step.
        if ($bareHost === 'localhost' || str_ends_with($bareHost, '.localhost')) {
            return self::REASON_LOOPBACK;
        }

        if (!$this->isIpLiteral($bareHost)) {
            return null;
        }

        return $this->classifyIp($bareHost);
    }

    /**
     * Classify a single IP address literal (v4 or v6). Returns a reason string
     * for unsafe addresses, null for public / routable addresses.
     *
     * Delegates range membership to `IpUtils::checkIp` for each audit-reason
     * category so all v4/v6 CIDR matching lives in one battle-tested Symfony
     * primitive. `filter_var(FILTER_FLAG_GLOBAL_RANGE)` remains the fallback
     * for the other RFC 6890 special-purpose ranges (documentation, shared
     * address space, benchmarking, etc.) that the lists do not name.
     */
    private function classifyIp(string $ip): ?string
    {
        // Canonicalize (drops leading zeros in v4, expands v6 shortcuts) and
        // unwrap IPv4-mapped (`::ffff:x.x.x.x`) and NAT64 (`64:ff9b::x.x.x.x`)
        // IPv6 so the embedded v4 address gets classified against the v4 CIDR
        // lists below rather than falling through as a public v6 address.
        $normalized = $this->normalizeIp($ip);
        if ($normalized === null) {
            return null;
        }

        if (IpUtils::checkIp($normalized, self::CLOUD_METADATA_IPS)) {
            return self::REASON_CLOUD_METADATA;
        }
        if (IpUtils::checkIp($normalized, self::LOOPBACK_RANGES)) {
            return self::REASON_LOOPBACK;
        }
        if (IpUtils::checkIp($normalized, self::LINK_LOCAL_RANGES)) {
            return self::REASON_LINK_LOCAL;
        }
        if (IpUtils::checkIp($normalized, self::PRIVATE_RANGES)) {
            return self::REASON_PRIVATE_NETWORK;
        }
        if (IpUtils::checkIp($normalized, self::IPV4_EMBEDDING_RANGES)) {
            return self::REASON_RESERVED;
        }

        // Other special-purpose ranges (documentation, shared address space,
        // benchmarking, broadcast, etc.) aren't covered by any of the above
        // CIDR lists. The address has already survived the
        // RFC1918/ULA/loopback/link-local checks, so if it is still not
        // globally reachable it is a reserved slice.
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE;
        if (filter_var($normalized, FILTER_VALIDATE_IP, $flags) === false) {
            return self::REASON_RESERVED;
        }
        return null;
    }

    /**
     * Canonicalize an IP literal and unwrap IPv4-mapped and NAT64 IPv6.
     * Returns null when `inet_pton` cannot parse the input (which means the
     * caller passed something that wasn't an IP literal after all).
     */
    private function normalizeIp(string $ip): ?string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        // IPv4-mapped (`::ffff:0:0/96`) and NAT64 (`64:ff9b::/96`) IPv6 carry
        // the v4 address in their last 32 bits: unwrap so the v4 CIDR lists match.
        $embedsIpv4 = str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")
            || IpUtils::checkIp($ip, self::NAT64_WELL_KNOWN_RANGE);
        if (strlen($packed) === 16 && $embedsIpv4) {
            $v4 = inet_ntop(substr($packed, 12));
            return is_string($v4) ? $v4 : null;
        }
        $canonical = inet_ntop($packed);
        return is_string($canonical) ? $canonical : null;
    }

    private function isIpLiteral(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP) !== false;
    }

    /**
     * Resolve $host to IPv4 addresses via `gethostbynamel`. Overridable so
     * tests can inject fixed addresses (see
     * SsrfSafeUrlValidatorIsolatedTest).
     *
     * @return list<string>
     */
    protected function resolveIpv4(string $host): array
    {
        $ipv4List = @gethostbynamel($host);
        return is_array($ipv4List) ? $ipv4List : [];
    }

    /**
     * Resolve $host to IPv6 addresses via `dns_get_record(..., DNS_AAAA)`.
     * Overridable so tests can inject fixed addresses.
     *
     * @return list<string>
     */
    protected function resolveIpv6(string $host): array
    {
        $addresses = [];
        // Suppress warnings on lookup failure — treat as "no records".
        $aaaa = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) {
            foreach ($aaaa as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }
        return $addresses;
    }
}
