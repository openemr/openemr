<?php

/**
 * Fetches and caches an OIDC provider's discovery document.
 *
 * Reads `<issuer>/.well-known/openid-configuration` and accepts it only when
 * the issuer and jwks_uri use https, its issuer matches the one asked for,
 * and its jwks_uri is on the issuer's host or on a host the caller trusts to
 * serve keys for another host (Firebase and Google Cloud Identity Platform
 * publish keys on www.googleapis.com for issuers on securetoken.google.com).
 * Otherwise a provider, or anyone who can change its document, could point
 * key fetches at an arbitrary host.
 *
 * The HTTP client decides which addresses the fetch may reach; pass an
 * SsrfSafeHttpClient in production.
 *
 * @see https://openid.net/specs/openid-connect-discovery-1_0.html
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Discovery;

use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use OpenEMR\Common\Utils\Json;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\StreamInterface;
use Psr\SimpleCache\CacheInterface;

final readonly class OidcDiscoveryClient
{
    /** A real discovery document is a few KiB; refuse anything larger than this. */
    public const MAX_DOCUMENT_BYTES = 65536;

    private const WELL_KNOWN_PATH = '/.well-known/openid-configuration';
    private const CACHE_KEY_PREFIX = 'oidc_discovery_';
    private const DEFAULT_TTL_SECONDS = 86400;

    /**
     * @param list<string> $crossHostJwksHosts hosts trusted to serve a jwks_uri for an issuer on another host
     * @param int $ttlSeconds must be positive: PSR-16 deletes an entry set with a TTL of zero or less
     * @throws \InvalidArgumentException when $ttlSeconds is not positive
     */
    public function __construct(
        private ClientInterface $httpClient,
        private CacheInterface $cache,
        private array $crossHostJwksHosts = [],
        private int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ) {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('OIDC discovery cache TTL must be at least one second');
        }
    }

    /**
     * Checks a cached document again on every call, so a narrower host list applies at once.
     *
     * @throws OidcDiscoveryException
     */
    public function getMetadata(string $issuerUrl): OidcProviderMetadata
    {
        self::assertIssuerUrl($issuerUrl);
        $cached = $this->cache->get(self::cacheKey($issuerUrl));
        if (is_string($cached)) {
            return $this->metadataFor($issuerUrl, $cached);
        }

        return $this->refreshMetadata($issuerUrl);
    }

    /**
     * Fetches the document even when the cache holds it, for example after
     * the provider rotated its keys.
     *
     * @throws OidcDiscoveryException
     */
    public function refreshMetadata(string $issuerUrl): OidcProviderMetadata
    {
        self::assertIssuerUrl($issuerUrl);
        $document = $this->fetchDocument(rtrim($issuerUrl, '/') . self::WELL_KNOWN_PATH);
        $metadata = $this->metadataFor($issuerUrl, $document);
        $this->cache->set(self::cacheKey($issuerUrl), $document, $this->ttlSeconds);

        return $metadata;
    }

    private static function cacheKey(string $issuerUrl): string
    {
        return self::CACHE_KEY_PREFIX . hash('sha256', $issuerUrl);
    }

    /**
     * @throws OidcDiscoveryException
     */
    private function fetchDocument(string $url): string
    {
        $request = new Request('GET', $url);
        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            throw new OidcDiscoveryException('Failed to fetch the OIDC discovery document', 0, $e);
        }

        $status = $response->getStatusCode();
        if ($status !== 200) {
            throw new OidcDiscoveryException('OIDC discovery endpoint returned HTTP ' . $status);
        }

        $document = self::readAtMost($response->getBody(), self::MAX_DOCUMENT_BYTES + 1);
        if (strlen($document) > self::MAX_DOCUMENT_BYTES) {
            throw new OidcDiscoveryException(
                'OIDC discovery document is larger than ' . self::MAX_DOCUMENT_BYTES . ' bytes',
            );
        }

        return $document;
    }

    /**
     * @throws OidcDiscoveryException
     */
    private static function readAtMost(StreamInterface $stream, int $limit): string
    {
        $contents = '';
        try {
            while (strlen($contents) < $limit && !$stream->eof()) {
                $chunk = $stream->read($limit - strlen($contents));
                if ($chunk === '') {
                    break;
                }
                $contents .= $chunk;
            }
        } catch (\RuntimeException $e) {
            throw new OidcDiscoveryException('Failed to read the OIDC discovery document', 0, $e);
        }

        return $contents;
    }

    /**
     * @throws OidcDiscoveryException
     */
    private function metadataFor(string $issuerUrl, string $document): OidcProviderMetadata
    {
        try {
            $decoded = Json::decode($document);
        } catch (\JsonException $e) {
            throw new OidcDiscoveryException('OIDC discovery document is not valid JSON', 0, $e);
        }
        if (!is_array($decoded)) {
            throw new OidcDiscoveryException('OIDC discovery document is not a JSON object');
        }

        $metadata = OidcProviderMetadata::fromDiscoveryDocument($decoded);

        // Discovery 1.0 section 4.3: the document's issuer must be the issuer
        // whose URL the client fetched it from.
        if (rtrim($metadata->issuer, '/') !== rtrim($issuerUrl, '/')) {
            throw new OidcDiscoveryException('OIDC discovery document names a different issuer');
        }

        $jwksHost = self::httpsHost($metadata->jwksUri);
        if (strcasecmp($jwksHost, self::httpsHost($issuerUrl)) !== 0 && !$this->isCrossHostJwksHost($jwksHost)) {
            throw new OidcDiscoveryException('jwks_uri is on neither the issuer host nor an allowed host');
        }

        return $metadata;
    }

    private function isCrossHostJwksHost(string $host): bool
    {
        foreach ($this->crossHostJwksHosts as $allowed) {
            if (strcasecmp($host, $allowed) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * OIDC Core section 1.2 allows an issuer identifier only a scheme, host, port and path.
     * Appending the well-known path to one with a query or fragment would fetch
     * the wrong document, and userinfo would hide the real host.
     *
     * @throws OidcDiscoveryException
     */
    private static function assertIssuerUrl(string $issuerUrl): void
    {
        self::httpsUri($issuerUrl);
        // Read the raw URL: PSR-7 getters return '' for an empty component too,
        // so `https://idp.example?` would pass a getter check. Neither `?` nor
        // `#` can appear unencoded in a scheme, host, port or path, and `@`
        // in the authority marks userinfo.
        $authority = explode('/', explode('://', $issuerUrl, 2)[1] ?? '', 2)[0];
        if (str_contains($issuerUrl, '?') || str_contains($issuerUrl, '#') || str_contains($authority, '@')) {
            throw new OidcDiscoveryException('OIDC issuer URL must not have a query, fragment or userinfo');
        }
    }

    /**
     * @throws OidcDiscoveryException when Guzzle can't parse the URL, or it isn't https, or it has no host
     */
    private static function httpsHost(string $url): string
    {
        return self::httpsUri($url)->getHost();
    }

    /**
     * Discovery 1.0 requires https for the issuer and RFC 8414 for jwks_uri.
     *
     * @throws OidcDiscoveryException when Guzzle can't parse the URL, or it isn't https, or it has no host
     */
    private static function httpsUri(string $url): Uri
    {
        try {
            $uri = new Uri($url);
        } catch (MalformedUriException $e) {
            throw new OidcDiscoveryException('OIDC URL is malformed', 0, $e);
        }
        if ($uri->getScheme() !== 'https') {
            throw new OidcDiscoveryException('OIDC URL must use https');
        }
        if ($uri->getHost() === '') {
            throw new OidcDiscoveryException('OIDC URL has no host');
        }

        return $uri;
    }
}
