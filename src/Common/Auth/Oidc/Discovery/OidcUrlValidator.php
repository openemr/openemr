<?php

/**
 * SSRF safety gate for outbound OIDC HTTP requests (discovery URL, jwks_uri).
 *
 * Production wiring should construct this with both flags enabled. The dev
 * composition root flips them off so the docker oidc-mock service (plain HTTP
 * on a private docker hostname) keeps working.
 *
 * Checks performed:
 *  - URL is parseable and has a host
 *  - scheme is https (or http when {@see $requireHttps} is false)
 *  - URL has no userinfo component (`user:pass@host`)
 *  - host matches an optional expected host (case-insensitive), unless it is an
 *    allow-listed cross-host jwks_uri target ({@see $allowedJwksHosts})
 *  - host does not resolve to a private/loopback/link-local/reserved IP range
 *    (only when {@see $blockPrivateIps} is true)
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Discovery;

use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Uri;
use OpenEMR\Common\Utils\ValidationUtils;

final readonly class OidcUrlValidator implements OidcHostResolverInterface
{
    /**
     * Maximum number of distinct IPs accepted from DNS for a single
     * host (CWE-400). Real-world A+AAAA RR sets
     * for production OIDC providers are well under 10 even with
     * dual-stack and anycast rotations. 16 leaves comfortable margin
     * while keeping the worst-case `CURLOPT_RESOLVE` string under a
     * kilobyte. Anything above this is treated as adversarial: an
     * attacker who controls authoritative DNS for an allow-listed
     * host could otherwise publish thousands of records to inflate
     * the per-IP validation loop and the resolve-entry string the
     * SSRF-safe HTTP client builds.
     */
    public const MAX_IPS_PER_HOST = 16;

    /**
     * @param list<string> $allowedJwksHosts Hosts that may serve a `jwks_uri`
     *        on a different host than the issuer (e.g. Firebase/GCIP, whose
     *        issuer is securetoken.google.com but whose JWKS is on
     *        www.googleapis.com). Such a host skips only the same-host pin;
     *        every other SSRF check (scheme, no userinfo, no private IP, DNS
     *        pinning) still applies. Empty means strict same-host for all.
     */
    public function __construct(
        private bool $requireHttps = true,
        private bool $blockPrivateIps = true,
        private OidcDnsResolverInterface $dnsResolver = new SystemOidcDnsResolver(),
        private array $allowedJwksHosts = [],
    ) {
    }

    /**
     * Parse a comma-separated host list, such as the oidc_jwks_allowed_hosts
     * global, into a clean list, dropping blank entries and surrounding
     * whitespace.
     *
     * @return list<string>
     */
    public static function parseHostList(string $csv): array
    {
        $hosts = array_map(trim(...), explode(',', $csv));

        return array_values(array_filter($hosts, static fn(string $host): bool => $host !== ''));
    }

    /**
     * Validate the URL of an OIDC discovery document
     * (`/.well-known/openid-configuration`). No host pinning; the issuer URL
     * itself is the host of record.
     *
     * @throws OidcUrlValidationException When any policy check fails.
     */
    public function validateDiscoveryUrl(string $discoveryUrl): void
    {
        $this->validate($discoveryUrl);
    }

    /**
     * Validate a `jwks_uri`. When an issuer URL is supplied, the jwks_uri host
     * must match the issuer host (case-insensitive) — this is the SSRF guard
     * against a discovery document that points jwks_uri at an attacker host.
     * Callers without an issuer (e.g. admin-registered client JWKS) pass null.
     *
     * @throws OidcUrlValidationException When any policy check fails.
     */
    public function validateJwksUri(string $jwksUri, ?string $issuerUrl = null): void
    {
        $expectedHost = null;
        if ($issuerUrl !== null) {
            $host = self::parse($issuerUrl)->getHost();
            if ($host !== '') {
                $expectedHost = $host;
            }
        }

        // A jwks_uri on an explicitly trusted host may serve keys cross-host.
        // Drop only the same-host pin and leave every other SSRF check in place.
        if ($expectedHost !== null && $this->isAllowedJwksHost(self::parse($jwksUri)->getHost())) {
            $expectedHost = null;
        }

        $this->validate($jwksUri, $expectedHost);
    }

    private function isAllowedJwksHost(string $host): bool
    {
        if ($host === '') {
            return false;
        }
        foreach ($this->allowedJwksHosts as $allowed) {
            if (strcasecmp($host, $allowed) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws OidcUrlValidationException When the URL cannot be parsed.
     */
    private static function parse(string $url): Uri
    {
        try {
            return new Uri($url);
        } catch (MalformedUriException $e) {
            throw new OidcUrlValidationException('URL is malformed', 0, $e);
        }
    }

    /**
     * @param string $url The URL to validate before issuing an outbound request.
     * @param string|null $expectedHost If non-null, the URL host must match exactly (case-insensitive).
     * @throws OidcUrlValidationException When any policy check fails.
     */
    private function validate(string $url, ?string $expectedHost = null): void
    {
        if ($url === '') {
            throw new OidcUrlValidationException('URL is required');
        }

        $uri = self::parse($url);

        // Uri lowercases the scheme and host.
        $scheme = $uri->getScheme();
        if ($this->requireHttps) {
            if ($scheme !== 'https') {
                throw new OidcUrlValidationException('URL must use https');
            }
        } else {
            if ($scheme !== 'https' && $scheme !== 'http') {
                throw new OidcUrlValidationException('URL must use http or https');
            }
        }

        if ($uri->getUserInfo() !== '') {
            throw new OidcUrlValidationException('URL must not contain credentials');
        }

        $host = $uri->getHost();
        if ($host === '') {
            throw new OidcUrlValidationException('URL host is required');
        }

        if ($expectedHost !== null && strcasecmp($host, $expectedHost) !== 0) {
            throw new OidcUrlValidationException('URL host does not match expected host');
        }

        if ($this->blockPrivateIps) {
            $this->assertNoPrivateIp($host);
        }
    }

    /**
     * Resolve $host to its A/AAAA records and validate each against the
     * privacy policy. Returns the list of resolved IPs so callers can pin
     * the network connection to exactly the IPs that were validated —
     * closing the DNS-rebinding/TOCTOU window between validate-time and
     * connect-time. {@see SsrfSafeHttpClient} is the primary consumer.
     *
     * IP-literal hosts pass through without DNS resolution. IPv6 literals
     * may arrive with surrounding brackets (Uri leaves them in for
     * `[::1]`-style URLs); strip them before validating and returning the IP.
     *
     * Honors the constructor flags: `blockPrivateIps=false` skips the
     * privacy check (dev mode allows docker private IPs) but still
     * resolves so callers can pin consistently.
     *
     * @return non-empty-list<string> Validated IPs in the order DNS returned them.
     * @throws OidcUrlValidationException When the host doesn't resolve, or
     *   when any resolved IP fails the privacy policy.
     */
    public function resolveAndAssert(string $host): array
    {
        if ($host === '') {
            throw new OidcUrlValidationException('URL host is required');
        }

        $bareHost = (str_starts_with($host, '[') && str_ends_with($host, ']'))
            ? substr($host, 1, -1)
            : $host;

        if (ValidationUtils::isValidIpAddress($bareHost)) {
            if ($this->blockPrivateIps && $this->isPrivateOrLocalIp($bareHost)) {
                throw new OidcUrlValidationException('URL host is a private/local address');
            }
            return [$bareHost];
        }

        $records = $this->dnsResolver->getRecords($host);
        if ($records === []) {
            throw new OidcUrlValidationException('URL host could not be resolved');
        }

        // Dedup keyed by IP — `dns_get_record` can legitimately return
        // duplicates (CNAME chains, rotating answers in caches) and an
        // attacker controlling DNS for an allow-listed host can pad the
        // answer with repeats to inflate the loop.
        $ipSet = [];
        foreach ($records as $rec) {
            $ip = null;
            if (isset($rec['ip']) && is_string($rec['ip'])) {
                $ip = $rec['ip'];
            } elseif (isset($rec['ipv6']) && is_string($rec['ipv6'])) {
                $ip = $rec['ipv6'];
            }
            if ($ip === null || $ip === '') {
                continue;
            }
            if ($this->blockPrivateIps && $this->isPrivateOrLocalIp($ip)) {
                throw new OidcUrlValidationException('URL host resolves to a private/local address');
            }
            $ipSet[$ip] = true;

            // Cap once we exceed the policy limit. Fail closed: an
            // oversized RR set is treated as adversarial intent (or a
            // misconfiguration that would only ever inflate the
            // CURLOPT_RESOLVE string downstream). Throwing here keeps
            // the validator's contract simple — callers see a single
            // structured exception type for any DoS-shaped surface.
            if (count($ipSet) > self::MAX_IPS_PER_HOST) {
                throw new OidcUrlValidationException(
                    'URL host has too many DNS records (over '
                    . self::MAX_IPS_PER_HOST . ')',
                );
            }
        }

        if ($ipSet === []) {
            throw new OidcUrlValidationException('URL host could not be resolved');
        }

        return array_keys($ipSet);
    }

    private function assertNoPrivateIp(string $host): void
    {
        // Validate-only: discard the resolved IPs. Used by the legacy
        // synchronous path (validateDiscoveryUrl / validateJwksUri at the
        // DCR storage boundary, where there's no fetch). Fetch-time
        // callers should use resolveAndAssert() and pin the connection.
        $this->resolveAndAssert($host);
    }

    private function isPrivateOrLocalIp(string $ip): bool
    {
        // FILTER_FLAG_NO_PRIV_RANGE blocks RFC1918 + IPv6 ULA (fc00::/7).
        // FILTER_FLAG_NO_RES_RANGE blocks loopback (127/8, ::1), link-local
        // (169.254/16, fe80::/10), multicast, and reserved ranges including
        // the cloud metadata IP.
        return !ValidationUtils::isValidIpAddress($ip, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }
}
