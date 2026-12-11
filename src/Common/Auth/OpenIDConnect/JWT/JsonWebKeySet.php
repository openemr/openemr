<?php

/**
 * JsonWebKeySet represents a signing key used for JWT signature verification.  It can take a JSON Web Key Set (JWKS)
 * as a string or as a URI.  If a URI is provided it will retrieve the JWKS and store them internally.
 *
 * Given a PSR-16 cache, a set fetched from a URI is cached for reuse. A token whose kid the cached set lacks
 * refetches the set, at most once per URI per cooldown, so a provider's key rotation is picked up early.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect\JWT;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Lcobucci\JWT\Signer\Key;
use Lcobucci\JWT\Signer\Key\InMemory;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Utils\HttpUtils;
use OpenEMR\Common\Utils\Json;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA\PublicKey;
use phpseclib3\Math\BigInteger;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheException;
use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException as CacheArgumentException;

class JsonWebKeySet implements Key
{
    /**
     * Largest JWKS document, in bytes, that a jwks_uri download may return.
     */
    public const MAX_JWKS_BYTES = 262144;

    /** Smallest RSA modulus accepted for signature verification; lcobucci's RSA signers refuse shorter keys. */
    public const MIN_RSA_MODULUS_BITS = 2048;

    /** Most keys a JWKS may hold. Providers publish a handful, current and previous; 50 leaves ample room. */
    public const MAX_JWKS_KEYS = 50;

    /** JSON nesting a JWKS may use. A key's array members ("key_ops", "x5c") sit at depth 5. */
    public const MAX_JWKS_DEPTH = 8;

    /** Largest decoded RSA modulus, in bytes: 8192 bits. */
    public const MAX_RSA_MODULUS_BYTES = 1024;

    /** Largest decoded RSA public exponent, in bytes. The usual 65537 takes 3. */
    public const MAX_RSA_EXPONENT_BYTES = 32;

    /** How long a fetched set stays cached, in seconds, unless an unknown kid refreshes it sooner. */
    public const DEFAULT_CACHE_TTL_SECONDS = 86400;

    /** An unknown kid refetches a cached set at most once per jwks_uri in this many seconds. */
    public const REFRESH_COOLDOWN_SECONDS = 60;

    private const CACHE_KEY_PREFIX = 'jwks_';

    private const REFRESH_COOLDOWN_KEY_PREFIX = 'jwks_refresh_';

    /**
     * @var non-empty-string
     */
    private string $content;

    /**
     * @var string
     */
    private $passphrase;

    /**
     * @var ClientInterface
     */
    private $httpClient;

    /** @var non-empty-list<object> */
    private array $jwks;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /** @var ?non-empty-string */
    private ?string $jwksUri = null;

    /** Whether the set came from the cache rather than from a fetch this instance made. */
    private bool $loadedFromCache = false;

    /**
     * @param mixed $jwks_uri Where to fetch the set; untyped, like $jwks, so a non-string is a JWKValidatorException.
     * @param mixed $jwks Inline JWKS document, used when $jwks_uri is empty.
     * @param ?CacheInterface $cache Caches sets fetched from $jwks_uri; null fetches every time.
     * @param int $cacheTtlSeconds Lifetime of a cached set.
     */
    public function __construct(
        ClientInterface $httpClient,
        $jwks_uri = null,
        $jwks = null,
        ?LoggerInterface $logger = null,
        private readonly ?CacheInterface $cache = null,
        private readonly int $cacheTtlSeconds = self::DEFAULT_CACHE_TTL_SECONDS,
    ) {
        $this->logger = $logger ?? ServiceContainer::getLogger();
        $this->setHttpClient($httpClient);
        $this->passphrase = '';

        if ($jwks_uri !== null && $jwks_uri !== '') {
            if (!is_string($jwks_uri)) {
                throw new JWKValidatorException('jwks_uri is not a string');
            }
            $this->jwksUri = $jwks_uri;
            [$this->content, $this->jwks] = $this->loadFromUri($jwks_uri);
            return;
        }
        if ($jwks === null || $jwks === '') {
            throw new JWKValidatorException('jwks_uri or jwks string must be provided');
        }
        if (!is_string($jwks)) {
            throw new JWKValidatorException('JWKS content is empty or not a string');
        }
        $this->jwks = self::parseKeys($jwks);
        $this->content = $jwks;
    }

    /**
     * Fetch the set from its jwks_uri again, bypassing the cache, and cache the result.
     *
     * Does nothing for a set built from inline content. On failure, including a set in which
     * no key converts to a public key, the current set and the cached entry are kept.
     *
     * @throws JWKValidatorException When the fetch fails or the document is not a usable key set.
     */
    public function refresh(): void
    {
        if ($this->jwksUri === null) {
            return;
        }
        [$content, $keys] = $this->fetch($this->jwksUri);
        if (!self::hasUsableKeyMaterial($keys)) {
            throw new JWKValidatorException('Refetched JWKS holds no key that converts to a public key');
        }
        $this->store($this->jwksUri, $content);
        $this->content = $content;
        $this->jwks = $keys;
        $this->loadedFromCache = false;
    }

    /**
     * Resolve the JWK with the given kid to a PEM public key.
     *
     * The kid must match exactly, and the key must be RSA. A JWK that declares "alg" must declare
     * the requested one; one without "alg" allows any. A declared "use" must be "sig" and a declared
     * "key_ops" must list "verify" (RFC 7517); malformed values exclude the key. When a cached set
     * has no such key, or its key material does not convert, the lookup refetches the set once,
     * subject to the refresh cooldown.
     *
     * @param non-empty-string $kid The JWT header "kid" value.
     * @param non-empty-string $alg The JWT header "alg" value (e.g. "RS384").
     * @throws JWKValidatorException When no key qualifies or its key material is unusable.
     */
    public function getSigningKeyAsPem(string $kid, string $alg): InMemory
    {
        $jwk = $this->findSigningKey($kid, $alg);
        if ($jwk !== null) {
            try {
                return self::jwkToPem($jwk);
            } catch (JWKValidatorException $exception) {
                // The provider may have repaired this key since the cache took its copy.
                if (!$this->claimRefresh()) {
                    throw $exception;
                }
            }
        } elseif (!$this->claimRefresh()) {
            throw $this->noSigningKey($kid, $alg);
        }

        $this->logger->debug('Refetching JWKS for the requested kid', ['kid' => $kid, 'jwks_uri' => $this->jwksUri]);
        $this->refresh();
        $jwk = $this->findSigningKey($kid, $alg);
        if ($jwk === null) {
            throw $this->noSigningKey($kid, $alg);
        }
        return self::jwkToPem($jwk);
    }

    private function noSigningKey(string $kid, string $alg): JWKValidatorException
    {
        $this->logger->debug('No JWK matches the requested kid and alg', ['kid' => $kid, 'alg' => $alg]);
        return new JWKValidatorException('No signing key found for the requested kid');
    }

    /**
     * Resolve the signing key for a token without a kid, when the set leaves no doubt which key signed it.
     *
     * Transitional: clients registered before kid was required may omit it. Succeeds only when exactly
     * one key passes the checks getSigningKeyAsPem() applies, apart from the kid match. A cached set is
     * never refetched here: without a kid, nothing shows that the provider rotated its keys.
     *
     * @param non-empty-string $alg The JWT header "alg" value (e.g. "RS384").
     * @throws JWKValidatorException When no key or more than one key qualifies, or the key material is unusable.
     */
    public function getSoleSigningKeyAsPem(string $alg): InMemory
    {
        $candidates = array_values(array_filter(
            $this->jwks,
            static fn (object $jwk): bool => self::isSelectable($jwk) && self::permitsAlg($jwk, $alg),
        ));
        if (count($candidates) !== 1) {
            throw new JWKValidatorException('JWT has no kid and the JWKS does not hold exactly one usable signing key');
        }

        return self::jwkToPem($candidates[0]);
    }

    private function findSigningKey(string $kid, string $alg): ?object
    {
        foreach ($this->jwks as $jwk) {
            // RFC 7517 lets keys of different types share a kid, so match on kid and the other checks together.
            if (
                (get_object_vars($jwk)['kid'] ?? null) === $kid
                && self::isSelectable($jwk)
                && self::permitsAlg($jwk, $alg)
            ) {
                return $jwk;
            }
        }
        return null;
    }

    /**
     * Decode a JWKS document into its keys. Every document is parsed before it is used or cached,
     * so an error page or a set that could verify nothing is never kept.
     *
     * @return non-empty-list<object>
     * @phpstan-assert non-empty-string $content
     * @throws JWKValidatorException When the document is empty or malformed, or no key in it could verify a signature.
     */
    private static function parseKeys(string $content): array
    {
        if ($content === '') {
            throw new JWKValidatorException('JWKS content is empty or not a string');
        }

        try {
            $jwks = Json::decodeObjects($content, self::MAX_JWKS_DEPTH);
        } catch (\JsonException $exception) {
            throw new JWKValidatorException('Malformed jwks missing keys property', 0, $exception);
        }
        // The is_array check rejects `{"keys":null}`, which would otherwise
        // reach array_filter() below and throw a TypeError.
        if (!is_object($jwks) || !property_exists($jwks, 'keys') || !is_array($jwks->keys)) {
            throw new JWKValidatorException('Malformed jwks missing keys property');
        }
        // Count before filtering, so a hostile set costs no per-key work.
        if (count($jwks->keys) > self::MAX_JWKS_KEYS) {
            throw new JWKValidatorException(sprintf('JWKS holds more than %d keys', self::MAX_JWKS_KEYS));
        }
        $keys = array_values(array_filter($jwks->keys, is_object(...)));
        if ($keys === [] || array_filter($keys, self::isSelectable(...)) === []) {
            throw new JWKValidatorException('JWKS holds no key usable for signature verification');
        }
        return $keys;
    }

    /**
     * Whether this key could verify a signature: an RSA key whose metadata permits verification.
     */
    private static function isSelectable(object $jwk): bool
    {
        $props = get_object_vars($jwk);
        return ($props['kty'] ?? null) === 'RSA'
            && (!array_key_exists('alg', $props) || is_string($props['alg']))
            && self::permitsVerification($props);
    }

    /**
     * Apply the optional RFC 7517 "use" and "key_ops" fields: an absent field allows
     * verification, and a present one must say so ("sig", or a list containing "verify").
     * A key_ops list must hold distinct strings, as RFC 7517 section 4.3 requires.
     *
     * @param array<mixed> $props
     */
    private static function permitsVerification(array $props): bool
    {
        if (array_key_exists('use', $props) && $props['use'] !== 'sig') {
            return false;
        }
        if (!array_key_exists('key_ops', $props)) {
            return true;
        }
        $ops = $props['key_ops'];
        if (!is_array($ops) || !array_is_list($ops)) {
            return false;
        }
        foreach ($ops as $op) {
            if (!is_string($op)) {
                return false;
            }
        }
        return count(array_unique($ops)) === count($ops) && in_array('verify', $ops, true);
    }

    /**
     * A JWK that declares "alg" must declare the requested one; a JWK without "alg" allows any.
     */
    private static function permitsAlg(object $jwk, string $alg): bool
    {
        $props = get_object_vars($jwk);
        return !array_key_exists('alg', $props) || $props['alg'] === $alg;
    }

    /**
     * @throws JWKValidatorException When the RSA parameters are missing, malformed, too large, or shorter than MIN_RSA_MODULUS_BITS.
     */
    private static function jwkToPem(object $jwk): InMemory
    {
        $props = get_object_vars($jwk);
        $n = $props['n'] ?? null;
        $e = $props['e'] ?? null;
        if (!is_string($n) || !is_string($e)) {
            throw new JWKValidatorException('RSA JWK missing "n" or "e" parameter');
        }

        // The decoder throws RangeException on characters outside the base64url
        // alphabet; callers only handle JWKValidatorException, so translate it.
        try {
            $decodedN = HttpUtils::base64url_decode($n);
            $decodedE = HttpUtils::base64url_decode($e);
        } catch (\RangeException $exception) {
            throw new JWKValidatorException('Invalid base64url encoding in RSA JWK parameters', 0, $exception);
        }
        if ($decodedN === '' || $decodedE === '') {
            throw new JWKValidatorException('RSA JWK parameters decoded to empty bytes');
        }
        // Verification cost grows with the modulus and exponent sizes, so bound
        // both before phpseclib loads the key.
        if (strlen($decodedN) > self::MAX_RSA_MODULUS_BYTES || strlen($decodedE) > self::MAX_RSA_EXPONENT_BYTES) {
            throw new JWKValidatorException('RSA JWK parameters exceed permitted size');
        }

        $rsaKey = PublicKeyLoader::load(['n' => new BigInteger($decodedN, 256), 'e' => new BigInteger($decodedE, 256)]);
        if (!$rsaKey instanceof PublicKey) {
            throw new JWKValidatorException('RSA JWK parameters did not load as an RSA public key');
        }
        $bits = $rsaKey->getLength();
        if ($bits < self::MIN_RSA_MODULUS_BITS) {
            throw new JWKValidatorException(sprintf(
                'RSA JWK modulus is %d bits; at least %d bits are required',
                $bits,
                self::MIN_RSA_MODULUS_BITS,
            ));
        }

        $pem = $rsaKey->toString('PKCS8');
        if (!is_string($pem) || $pem === '') {
            throw new JWKValidatorException('RSA JWK could not be encoded as PEM');
        }

        return InMemory::plainText($pem);
    }

    public function setHttpClient(ClientInterface $client): void
    {
        $this->httpClient = $client;
    }

    public function getHttpClient(): ClientInterface
    {
        return $this->httpClient;
    }

    /**
     * @param string $jwk_uri
     * @return string
     * @throws JWKValidatorException When the request fails or the endpoint answers with a status other than 200.
     */
    protected function getJWKFromUri($jwk_uri)
    {
        try {
            $request = new Request('GET', $jwk_uri);
            $response = $this->httpClient->sendRequest($request);
            $json = $response->getBody()->getContents();
        } catch (RequestException | ConnectException $exception) {
            throw new JWKValidatorException("failed to retrieve jwk contents from jwk_uri", 0, $exception);
        } catch (\Throwable $exception) {
            $this->logger->error("Failed to retrieve jwk contents from jwk_uri and unknown error occurred", ['exception' => $exception, 'jwk_uri' => $jwk_uri]);
            throw new JWKValidatorException("failed to retrieve jwk contents from jwk_uri", 0, $exception);
        }

        // PSR-18 clients return 4xx and 5xx responses instead of throwing them.
        $status = $response->getStatusCode();
        if ($status !== 200) {
            throw new JWKValidatorException(sprintf('JWKS endpoint returned HTTP status %d', $status));
        }
        return $json;
    }

    /**
     * Load the set from the cache, or fetch it when the cache has no usable copy.
     *
     * @param non-empty-string $jwksUri
     * @return array{non-empty-string, non-empty-list<object>}
     * @throws JWKValidatorException When the fetch fails or the document is not a usable key set.
     */
    private function loadFromUri(string $jwksUri): array
    {
        $cached = $this->readCache($jwksUri);
        if ($cached !== null) {
            $this->loadedFromCache = true;
            return $cached;
        }

        [$content, $keys] = $this->fetch($jwksUri);
        if (!$this->cache instanceof CacheInterface) {
            return [$content, $keys];
        }
        // Lookup errors still come from the key itself, but a set that could verify
        // nothing stays out of the cache, so the next request fetches it again.
        if (self::hasUsableKeyMaterial($keys)) {
            $this->store($jwksUri, $content);
        } else {
            $this->logger->warning(
                'JWKS holds no key that converts to a public key; not caching',
                ['jwks_uri' => $jwksUri],
            );
        }
        return [$content, $keys];
    }

    /**
     * @param non-empty-string $jwksUri
     * @return array{non-empty-string, non-empty-list<object>}
     * @throws JWKValidatorException When the fetch fails or the document is not a usable key set.
     */
    private function fetch(string $jwksUri): array
    {
        $content = $this->getJWKFromUri($jwksUri);
        $keys = self::parseKeys($content);
        $this->logger->debug('Retrieved jwk content from jwks_uri', ['jwks_uri' => $jwksUri]);
        return [$content, $keys];
    }

    private function store(string $jwksUri, string $content): void
    {
        if (!$this->cache instanceof CacheInterface) {
            return;
        }
        try {
            $this->cache->set(self::cacheKey(self::CACHE_KEY_PREFIX, $jwksUri), $content, $this->cacheTtlSeconds);
        } catch (CacheException | CacheArgumentException | \RuntimeException $exception) {
            $this->logger->warning('JWKS cache write failed', ['jwks_uri' => $jwksUri, 'exception' => $exception]);
        }
    }

    /**
     * Return the cached set, or null when there is none, the cache fails, or the entry does not parse.
     *
     * @return ?array{non-empty-string, non-empty-list<object>}
     */
    private function readCache(string $jwksUri): ?array
    {
        if (!$this->cache instanceof CacheInterface) {
            return null;
        }
        try {
            $cached = $this->cache->get(self::cacheKey(self::CACHE_KEY_PREFIX, $jwksUri));
        } catch (CacheException | CacheArgumentException | \RuntimeException $exception) {
            $this->logger->warning(
                'JWKS cache read failed; fetching instead',
                ['jwks_uri' => $jwksUri, 'exception' => $exception],
            );
            return null;
        }
        if (!is_string($cached) || $cached === '') {
            return null;
        }

        try {
            $keys = self::parseKeys($cached);
        } catch (JWKValidatorException $exception) {
            $this->logger->warning(
                'Cached JWKS is not a usable key set; fetching instead',
                ['jwks_uri' => $jwksUri, 'exception' => $exception],
            );
            return null;
        }
        $this->logger->debug('Retrieved jwk content from cache', ['jwks_uri' => $jwksUri]);
        return [$cached, $keys];
    }

    /**
     * Decide whether an unknown kid may refetch the set.
     *
     * The kid comes from an unverified token header, so every refetch it causes must be rate-limited.
     * A set this instance fetched is already current. A cached set refetches at most once per jwks_uri
     * per REFRESH_COOLDOWN_SECONDS, recorded in the shared cache; when that record can't be read or
     * written, no refetch happens.
     */
    private function claimRefresh(): bool
    {
        if ($this->jwksUri === null || !$this->cache instanceof CacheInterface || !$this->loadedFromCache) {
            return false;
        }

        $cooldownKey = self::cacheKey(self::REFRESH_COOLDOWN_KEY_PREFIX, $this->jwksUri);
        try {
            if ($this->cache->has($cooldownKey)) {
                return false;
            }
            $recorded = $this->cache->set($cooldownKey, true, self::REFRESH_COOLDOWN_SECONDS);
        } catch (CacheException | CacheArgumentException | \RuntimeException $exception) {
            $this->logger->warning(
                'JWKS refresh cooldown unavailable; not refetching',
                ['jwks_uri' => $this->jwksUri, 'exception' => $exception],
            );
            return false;
        }
        if (!$recorded) {
            $this->logger->warning(
                'JWKS refresh cooldown could not be recorded; not refetching',
                ['jwks_uri' => $this->jwksUri],
            );
        }
        return $recorded;
    }

    /**
     * Whether any selectable key in the set converts to a public key.
     *
     * @param list<object> $keys
     */
    private static function hasUsableKeyMaterial(array $keys): bool
    {
        foreach (array_filter($keys, self::isSelectable(...)) as $jwk) {
            try {
                self::jwkToPem($jwk);
                return true;
            } catch (JWKValidatorException) {
                continue;
            }
        }
        return false;
    }

    private static function cacheKey(string $prefix, string $jwksUri): string
    {
        // PSR-16 reserves characters a URI may contain and guarantees keys only up to
        // 64 characters, so key on one sha256 hex digest. The space keeps the prefixes'
        // inputs apart, since neither prefix contains one.
        return hash('sha256', $prefix . ' ' . $jwksUri);
    }

    /** @return non-empty-string */
    public function contents(): string
    {
        return $this->content;
    }

    public function passphrase(): string
    {
        return $this->passphrase;
    }
}
