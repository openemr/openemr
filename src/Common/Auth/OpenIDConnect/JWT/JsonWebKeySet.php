<?php

/**
 * JsonWebKeySet represents a signing key used for JWT signature verification.  It can take a JSON Web Key Set (JWKS)
 * as a string or as a URI.  If a URI is provided it will retrieve the JWKS and store them internally.
 *
 * When a PSR-16 cache is supplied, JWKS documents fetched from a URI are cached to avoid
 * re-fetching on every instantiation. Cache failures fall back to HTTP so cache problems
 * never break signature verification.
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
use phpseclib3\Math\BigInteger;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

class JsonWebKeySet implements Key
{
    /** Cache key prefix for JWKS documents fetched by URI. */
    private const CACHE_KEY_PREFIX = 'oidc_jwks_';

    /** Default TTL for cached JWKS documents in seconds. */
    private const DEFAULT_CACHE_TTL_SECONDS = 86400;

    /** Cache key prefix recording the last forced refresh of a JWKS URI. */
    private const REFRESH_COOLDOWN_KEY_PREFIX = 'oidc_jwks_refresh_';

    /** At most one forced refresh per JWKS URI in this many seconds. */
    private const REFRESH_COOLDOWN_SECONDS = 60;

    // Bounds against attacker-controlled JWKS content (CWE-400). DCR and
    // admin-supplied jwks_uri are the reachable surfaces; SsrfSafeHttpClient
    // confines the destination, but doesn't bound what comes back. Real
    // JWKS documents are tiny (Auth0 ~10KB, Google ~5KB, 50 rotated keys
    // ~30KB), so generous caps below are well above any legitimate value
    // while rejecting obviously-pathological responses.

    /** 256 KiB — ample for ~400 RSA JWKs in JSON form. */
    public const MAX_JWKS_BYTES = 262144;

    /** Real-world JWKS documents publish 1–5 keys; 50 is 10× headroom. */
    private const MAX_JWKS_KEYS = 50;

    /** Decoded modulus byte cap. 1024 bytes = 8192-bit RSA — well above the 4096-bit ceiling most providers use. */
    private const MAX_RSA_MODULUS_BYTES = 1024;

    /** lcobucci's RSA signers refuse shorter keys; checking here names the cause in the log. */
    public const MIN_RSA_MODULUS_BITS = 2048;

    /** Decoded exponent byte cap. RSA exponents are tiny (65537 = 3 bytes); 32 is overkill protection. */
    private const MAX_RSA_EXPONENT_BYTES = 32;

    /** Encoded-length cap for `n`. Protects the base64url-decode buffer allocation itself. ceil(1024 * 4 / 3) = 1366. */
    private const MAX_RSA_MODULUS_BASE64URL_LEN = 1366;

    /** Encoded-length cap for `e`. ceil(32 * 4 / 3) = 44. */
    private const MAX_RSA_EXPONENT_BASE64URL_LEN = 44;

    /**
     * @var string
     */
    private $content;

    /**
     * @var string
     */
    private $passphrase;

    /**
     * @var ClientInterface
     */
    private $httpClient;

    /** @var list<object> */
    private array $jwks = [];

    /**
     * @var LoggerInterface
     */
    private $logger;

    private ?string $jwksUri = null;

    /** Whether the loaded key set came from the cache rather than a fetch made by this instance. */
    private bool $loadedFromCache = false;

    public function __construct(
        ClientInterface $httpClient,
        ?string $jwks_uri = null,
        ?string $jwks = null,
        ?LoggerInterface $logger = null,
        private readonly ?CacheInterface $cache = null,
        private readonly int $cacheTtlSeconds = self::DEFAULT_CACHE_TTL_SECONDS,
    ) {
        $this->logger = $logger ?? ServiceContainer::getLogger();
        $this->setHttpClient($httpClient);

        $passphrase = '';
        if ($jwks_uri !== null && $jwks_uri !== '') {
            $this->jwksUri = $jwks_uri;
            $content = $this->getJWKFromUriWithCache($jwks_uri);
        } elseif ($jwks !== null && $jwks !== '') {
            $content = $jwks;
        } else {
            throw new JWKValidatorException("jwks_uri or jwks string must be provided");
        }

        $this->jwks = $this->parseKeys($content);
        $this->content = $content;
        $this->passphrase = $passphrase;
    }

    /**
     * Decode a JWKS document and return its keys, or throw if it is not a usable key set.
     *
     * CWE-248: malformed JSON must not reach property_exists() as null and fatal.
     * Every path that stores or caches a document parses it here first, so an error page,
     * an oversized document, or a set with no key that could verify a signature is never kept.
     *
     * @return non-empty-list<object>
     * @throws JWKValidatorException
     */
    private function parseKeys(string $json): array
    {
        if (strlen($json) > self::MAX_JWKS_BYTES) {
            throw new JWKValidatorException('JWKS document too large (over ' . self::MAX_JWKS_BYTES . ' bytes)');
        }
        try {
            $decoded = Json::decodeObjects($json);
        } catch (\JsonException $exception) {
            throw new JWKValidatorException('Malformed JWKS: invalid JSON', 0, $exception);
        }
        if (!is_object($decoded)) {
            throw new JWKValidatorException('Malformed JWKS: invalid JSON');
        }
        if (!property_exists($decoded, 'keys') || !is_array($decoded->keys)) {
            throw new JWKValidatorException('Malformed JWKS: missing or invalid keys');
        }
        $keys = $this->extractKeys($decoded);
        if ($keys === []) {
            throw new JWKValidatorException('Malformed JWKS: no valid keys');
        }
        if (array_filter($keys, self::isSelectable(...)) === []) {
            throw new JWKValidatorException('Malformed JWKS: no key usable for signature verification');
        }
        return $keys;
    }

    /**
     * Whether a signing-key lookup could ever return this key: an RSA key whose metadata permits verification.
     *
     * A key without a kid stays selectable so getSoleSigningKeyAsPem() can serve legacy clients.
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
     * Narrow the decoded JWKS document's "keys" array to a list of objects.
     *
     * @return list<object>
     */
    private function extractKeys(mixed $decoded): array
    {
        if (!is_object($decoded) || !property_exists($decoded, 'keys') || !is_array($decoded->keys)) {
            return [];
        }

        // Cap the key count: a real JWKS document publishes 1-5 keys
        // (current + previous for rotation). A document with many more is
        // either misconfigured or hostile (CWE-400).
        // Reject before iterating — the loop body is cheap individually
        // but cumulative work scales with this list.
        if (count($decoded->keys) > self::MAX_JWKS_KEYS) {
            throw new JWKValidatorException(
                'JWKS contains too many keys (max ' . self::MAX_JWKS_KEYS . ')',
            );
        }

        $keys = [];
        foreach ($decoded->keys as $key) {
            if (is_object($key)) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    /**
     * Force-refresh the JWKS from its URI, bypassing the cache read path.
     *
     * Intended for key-rotation scenarios: when a token's kid isn't present
     * in the currently-loaded JWKS, a fresh fetch may bring newly rotated
     * keys. Cache is re-populated on success. No-op when the set was
     * constructed from inline JWKS content (no URI to refresh from).
     *
     * @throws JWKValidatorException If the re-fetched document is malformed.
     */
    public function refresh(): void
    {
        if ($this->jwksUri === null) {
            return;
        }

        $json = $this->getJWKFromUri($this->jwksUri);
        $keys = $this->parseKeys($json);

        if ($this->cache !== null) {
            $cacheKey = self::CACHE_KEY_PREFIX . hash('sha256', $this->jwksUri);
            try {
                $this->cache->set($cacheKey, $json, $this->cacheTtlSeconds);
            } catch (\RuntimeException | \InvalidArgumentException $exception) {
                $this->logger->warning(
                    'JWKS cache write failed on refresh',
                    ['jwks_uri' => $this->jwksUri, 'exception' => $exception],
                );
            }
        }

        $this->jwks = $keys;
        $this->content = $json;
        $this->loadedFromCache = false;
    }

    /**
     * Resolve a specific JWK by kid and algorithm to a PEM-wrapped signing key.
     *
     * The kid must match exactly. A JWK that declares "alg" must match the
     * requested algorithm; one without "alg" is accepted. A declared "use"
     * must be "sig" and a declared "key_ops" must list "verify" (RFC 7517);
     * malformed values exclude the key. An unknown kid refreshes a cached JWKS at most
     * once per URI per cooldown (see claimRefresh()), then fails.
     *
     * @param non-empty-string $kid The JWT header "kid" value.
     * @param non-empty-string $alg The JWT header "alg" value (e.g. "RS256").
     * @throws JWKValidatorException On unknown kid, unsupported key type, or malformed key material.
     */
    public function getSigningKeyAsPem(string $kid, string $alg): InMemory
    {
        $jwk = $this->findJwkStrict($kid, $alg);
        if ($jwk === null && $this->claimRefresh()) {
            $this->refresh();
            $jwk = $this->findJwkStrict($kid, $alg);
        }

        if ($jwk === null) {
            throw new JWKValidatorException('No signing key found for the requested kid');
        }

        return $this->jwkToPem($jwk);
    }

    /**
     * Resolve the signing key for a token without a kid, when the set leaves no doubt which key signed it.
     *
     * Transitional: clients registered before kid was required may omit it. Succeeds only when exactly
     * one key passes the checks getSigningKeyAsPem() applies, apart from the kid match. A cached set is
     * not refreshed, because without a kid there is no unknown key to signal a rotation.
     *
     * @param non-empty-string $alg The JWT header "alg" value (e.g. "RS384").
     * @throws JWKValidatorException When no key or more than one key qualifies, or the key material is malformed.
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

        return $this->jwkToPem($candidates[0]);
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
     * Decide whether an unknown kid may refetch the key set (CWE-400).
     *
     * The kid comes from an unverified token header, so an unlimited refetch lets any caller
     * make each request fetch the JWKS. A set this instance fetched itself is already current;
     * only a cached set refreshes, at most once per URI per cooldown, recorded in the shared cache.
     */
    private function claimRefresh(): bool
    {
        if ($this->jwksUri === null || $this->cache === null || !$this->loadedFromCache) {
            return false;
        }

        $cooldownKey = self::REFRESH_COOLDOWN_KEY_PREFIX . hash('sha256', $this->jwksUri);
        try {
            if ($this->cache->has($cooldownKey)) {
                return false;
            }
            $recorded = $this->cache->set($cooldownKey, 1, self::REFRESH_COOLDOWN_SECONDS);
        } catch (\RuntimeException | \InvalidArgumentException $exception) {
            $this->logger->warning(
                'JWKS refresh cooldown unavailable; skipping refresh',
                ['jwks_uri' => $this->jwksUri, 'exception' => $exception],
            );
            return false;
        }

        // PSR-16 set() reports some failures by returning false instead of throwing.
        if ($recorded) {
            return true;
        }
        $this->logger->warning(
            'JWKS refresh cooldown could not be recorded; skipping refresh',
            ['jwks_uri' => $this->jwksUri],
        );
        return false;
    }

    private function findJwkStrict(string $kid, string $alg): ?object
    {
        foreach ($this->jwks as $jwk) {
            $props = get_object_vars($jwk);
            // RFC 7517 lets keys of different types share a kid. jwkToPem()
            // converts only RSA keys, so skip the rest instead of selecting
            // one it would reject.
            if (
                ($props['kid'] ?? null) !== $kid
                || ($props['kty'] ?? null) !== 'RSA'
                || !self::permitsVerification($props)
            ) {
                continue;
            }
            if (!self::permitsAlg($jwk, $alg)) {
                continue;
            }
            return $jwk;
        }
        return null;
    }

    private function jwkToPem(object $jwk): InMemory
    {
        $props = get_object_vars($jwk);

        $kty = isset($props['kty']) && is_string($props['kty']) ? $props['kty'] : null;
        if ($kty !== 'RSA') {
            throw new JWKValidatorException('Unsupported JWK key type: ' . ($kty ?? 'unknown'));
        }

        $n = isset($props['n']) && is_string($props['n']) ? $props['n'] : null;
        $e = isset($props['e']) && is_string($props['e']) ? $props['e'] : null;
        if ($n === null || $e === null) {
            throw new JWKValidatorException('RSA JWK missing "n" or "e" parameter');
        }

        // CWE-400. Cap RSA modulus and exponent
        // sizes so an attacker-supplied JWK can't drive expensive
        // BigInteger / PublicKeyLoader::load work. Two checks per
        // value: the encoded-string length is checked first (bounds the
        // base64url-decode buffer allocation itself), then the decoded
        // byte length (the actual semantic limit phpseclib will see).
        if (
            strlen($n) > self::MAX_RSA_MODULUS_BASE64URL_LEN
            || strlen($e) > self::MAX_RSA_EXPONENT_BASE64URL_LEN
        ) {
            throw new JWKValidatorException('RSA JWK parameters exceed permitted size');
        }

        // CWE-248. HttpUtils::base64url_decode delegates
        // to ParagonIE's Base64UrlSafe::decode, which throws
        // RangeException on malformed input. Without the try/catch,
        // a JWK with garbage `n` or `e` propagates the raw exception
        // up through callers that only catch JWKValidatorException
        // and lands as a 500 — letting an
        // attacker who can influence JWKS content drop validation
        // attempts cleanly. Wrap the throw with the validator's own
        // exception type so upstream callers fail closed with their
        // documented "invalid token" path.
        try {
            $decodedN = HttpUtils::base64url_decode($n);
            $decodedE = HttpUtils::base64url_decode($e);
        } catch (\Throwable $exception) {
            throw new JWKValidatorException(
                'Invalid base64url encoding in RSA JWK parameters',
                0,
                $exception,
            );
        }
        if ($decodedN === '' || $decodedE === '') {
            throw new JWKValidatorException('RSA JWK parameters decoded to empty bytes');
        }
        if (
            strlen($decodedN) > self::MAX_RSA_MODULUS_BYTES
            || strlen($decodedE) > self::MAX_RSA_EXPONENT_BYTES
        ) {
            throw new JWKValidatorException('RSA JWK parameters exceed permitted size');
        }

        $bigN = new BigInteger($decodedN, 256);
        $bigE = new BigInteger($decodedE, 256);

        $rsaKey = PublicKeyLoader::load(['n' => $bigN, 'e' => $bigE]);
        if (!$rsaKey instanceof \phpseclib3\Crypt\RSA\PublicKey) {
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
    /**
     * Returns a JWK that matches the given key id and algorithm in the JWK Set.
     * @param $kid The key id for the JWK we are attempting to retrieve
     * @param $alg The algorithm for the JWK we are attempting to retrieve
     * @return object
     */
    public function getJSONWebKey($kid, $alg)
    {
        $this->logger->debug("JsonWebKeySet::getJSONWebKey() Attempting to find web key for kid & alg", ['kid' => $kid, 'alg' => $alg]);
        foreach ($this->jwks as $key) {
            $props = get_object_vars($key);
            $kty = $props['kty'] ?? null;
            $keyKid = $props['kid'] ?? null;
            $keyAlg = $props['alg'] ?? null;
            if ($kty === 'RSA') {
                if (!isset($kid) || $keyKid === $kid) {
                    return $key;
                }
            } else {
                if ($keyAlg !== null && $keyAlg === $alg && $keyKid === $kid) {
                    return $key;
                }
            }
        }
        $this->logger->debug("Failed to find jwk key");
        return null;
    }

    public function setHttpClient(?ClientInterface $client)
    {
        $this->httpClient = $client;
    }

    public function getHttpClient(): ClientInterface
    {
        return $this->httpClient;
    }

    protected function getJWKFromUri(string $jwk_uri): string
    {
        try {
            $request = new Request('GET', $jwk_uri);
            $response = $this->httpClient->sendRequest($request);

            // PSR-18 clients return 4xx/5xx responses rather than throwing,
            // so an error page would otherwise be parsed, and cached, as JWKS.
            $status = $response->getStatusCode();
            if ($status !== 200) {
                throw new JWKValidatorException('JWKS endpoint returned HTTP status ' . $status);
            }

            // CWE-400. Bound the response body so an
            // attacker-controlled jwks_uri can't drive memory exhaustion
            // by returning a huge document. Two checks for belt-and-braces:
            //   1. Honest server with Content-Length: bail before reading.
            //   2. Chunked / lying server: read up to MAX+1 bytes from the
            //      stream and detect overflow. PSR-7 read() may return
            //      fewer bytes than requested per call, so loop until EOF
            //      or the cap.
            $contentLength = $response->getHeaderLine('Content-Length');
            if ($contentLength !== '' && (int) $contentLength > self::MAX_JWKS_BYTES) {
                throw new JWKValidatorException(
                    'JWKS response too large (Content-Length ' . $contentLength . ')',
                );
            }

            $stream = $response->getBody();
            $json = '';
            while (!$stream->eof() && strlen($json) <= self::MAX_JWKS_BYTES) {
                $chunk = $stream->read(8192);
                if ($chunk === '') {
                    break;
                }
                $json .= $chunk;
            }
            if (strlen($json) > self::MAX_JWKS_BYTES) {
                throw new JWKValidatorException(
                    'JWKS response too large (body exceeded ' . self::MAX_JWKS_BYTES . ' bytes)',
                );
            }
            return $json;
        } catch (JWKValidatorException $exception) {
            // Already shaped correctly; re-throw without re-wrapping so
            // the size-limit message reaches the caller intact.
            throw $exception;
        } catch (RequestException | ConnectException $exception) {
            throw new JWKValidatorException("failed to retrieve jwk contents from jwk_uri", 0, $exception);
        } catch (\Throwable $exception) {
            $this->logger->error("Failed to retrieve jwk contents from jwk_uri and unknown error occurred", ['exception' => $exception, 'jwk_uri' => $jwk_uri]);
            throw new JWKValidatorException("failed to retrieve jwk contents from jwk_uri", 0, $exception);
        }
    }

    /**
     * Fetch JWKS by URI, consulting the injected cache when one is available.
     *
     * Cache failures are logged and fall through to HTTP so a broken cache backend
     * never breaks signature verification. A fetched document is cached only once
     * it parses, and a cached one that no longer parses is fetched again.
     */
    private function getJWKFromUriWithCache(string $jwksUri): string
    {
        if ($this->cache === null) {
            $json = $this->getJWKFromUri($jwksUri);
            $this->logger->debug('Retrieved jwk content from jwks_uri', ['jwks_uri' => $jwksUri]);
            return $json;
        }

        $cacheKey = self::CACHE_KEY_PREFIX . hash('sha256', $jwksUri);
        $cached = $this->readCachedJwks($cacheKey, $jwksUri);
        if ($cached !== null) {
            $this->loadedFromCache = true;
            return $cached;
        }

        $json = $this->getJWKFromUri($jwksUri);
        $this->logger->debug('Retrieved jwk content from jwks_uri', ['jwks_uri' => $jwksUri]);
        $this->parseKeys($json);

        try {
            $this->cache->set($cacheKey, $json, $this->cacheTtlSeconds);
        } catch (\RuntimeException | \InvalidArgumentException $exception) {
            $this->logger->warning(
                'JWKS cache write failed',
                ['jwks_uri' => $jwksUri, 'exception' => $exception],
            );
        }

        return $json;
    }

    /**
     * Return the cached JWKS document, or null when there is none, the cache fails,
     * or the entry is not a usable key set (written before entries were validated).
     */
    private function readCachedJwks(string $cacheKey, string $jwksUri): ?string
    {
        try {
            $cached = $this->cache?->get($cacheKey);
        } catch (\RuntimeException | \InvalidArgumentException $exception) {
            $this->logger->warning(
                'JWKS cache read failed, falling back to HTTP',
                ['jwks_uri' => $jwksUri, 'exception' => $exception],
            );
            return null;
        }
        if (!is_string($cached) || $cached === '') {
            return null;
        }

        try {
            $this->parseKeys($cached);
        } catch (JWKValidatorException $exception) {
            $this->logger->warning(
                'Cached JWKS is not a usable key set, fetching again',
                ['jwks_uri' => $jwksUri, 'exception' => $exception],
            );
            return null;
        }

        $this->logger->debug('Retrieved jwk content from cache', ['jwks_uri' => $jwksUri]);
        return $cached;
    }

    /** @return non-empty-string */
    public function contents(): string
    {
        if ($this->content === '') {
            throw new JWKValidatorException('JWKS content is empty');
        }
        return $this->content;
    }

    /** @return string */
    public function passphrase(): string
    {
        return $this->passphrase;
    }
}
