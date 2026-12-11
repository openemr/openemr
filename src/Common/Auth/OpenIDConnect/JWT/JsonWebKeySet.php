<?php

/**
 * JsonWebKeySet represents a signing key used for JWT signature verification.  It can take a JSON Web Key Set (JWKS)
 * as a string or as a URI.  If a URI is provided it will retrieve the JWKS and store them internally.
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
use OpenEMR\BC\Deprecation;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Utils\HttpUtils;
use OpenEMR\Common\Utils\Json;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA\PublicKey;
use phpseclib3\Math\BigInteger;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;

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

    /**
     * @var non-empty-string
     */
    private readonly string $content;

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

    public function __construct(ClientInterface $httpClient, $jwks_uri = null, $jwks = null, ?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? ServiceContainer::getLogger();
        $this->setHttpClient($httpClient);

        $passphrase = '';
        if (empty($jwks_uri) && empty($jwks)) {
            throw new JWKValidatorException("jwks_uri or jwks string must be provided");
        }
        $content = $jwks;
        if (!empty($jwks_uri)) {
            // TODO: for optimization in the future we can cache these, SPEC says we should do this as a best practice
            // since access tokens can't be longer than 5 minutes, but since it's optional we'll leave it out for now.
            $content = $this->getJWKFromUri($jwks_uri);
            $this->logger->debug("Retrieved jwk content from jwks_uri", ['jwks_uri' => $jwks_uri]);
        }

        if (!is_string($content) || $content === '') {
            throw new JWKValidatorException('JWKS content is empty or not a string');
        }

        // grab the keys array from the content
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
        $this->jwks = array_values(array_filter($jwks->keys, is_object(...)));

        $this->content = $content;
        $this->passphrase = $passphrase;
    }
    /**
     * Resolve the JWK with the given kid to a PEM public key.
     *
     * The kid must match exactly, and the key must be RSA. A JWK that declares "alg" must declare
     * the requested one; one without "alg" allows any. A declared "use" must be "sig" and a declared
     * "key_ops" must list "verify" (RFC 7517); malformed values exclude the key.
     *
     * @param non-empty-string $kid The JWT header "kid" value.
     * @param non-empty-string $alg The JWT header "alg" value (e.g. "RS384").
     * @throws JWKValidatorException When no key qualifies or its key material is unusable.
     */
    public function getSigningKeyAsPem(string $kid, string $alg): InMemory
    {
        foreach ($this->jwks as $jwk) {
            // RFC 7517 lets keys of different types share a kid, so match on kid and the other checks together.
            if ((get_object_vars($jwk)['kid'] ?? null) === $kid && self::isSelectable($jwk) && self::permitsAlg($jwk, $alg)) {
                return $this->jwkToPem($jwk);
            }
        }
        $this->logger->debug('No JWK matches the requested kid and alg', ['kid' => $kid, 'alg' => $alg]);
        throw new JWKValidatorException('No signing key found for the requested kid');
    }

    /**
     * Resolve the signing key for a token without a kid, when the set leaves no doubt which key signed it.
     *
     * Transitional: clients registered before kid was required may omit it. Succeeds only when exactly
     * one key passes the checks getSigningKeyAsPem() applies, apart from the kid match.
     *
     * @param non-empty-string $alg The JWT header "alg" value (e.g. "RS384").
     * @throws JWKValidatorException When no key or more than one key qualifies, or the key material is unusable.
     * @deprecated since 8.8.0; client assertions must carry a kid, so nothing calls this.
     *             Scheduled for removal no earlier than 8.9.0. Use getSigningKeyAsPem().
     */
    public function getSoleSigningKeyAsPem(string $alg): InMemory
    {
        Deprecation::emit('JsonWebKeySet::getSoleSigningKeyAsPem() is deprecated; use getSigningKeyAsPem().');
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
    private function jwkToPem(object $jwk): InMemory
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

    protected function getJWKFromUri($jwk_uri)
    {
        try {
            $request = new Request('GET', $jwk_uri);
            $body = $this->httpClient->sendRequest($request)->getBody();
            $json = $body->getContents();
            return $json;
        } catch (RequestException | ConnectException $exception) {
            throw new JWKValidatorException("failed to retrieve jwk contents from jwk_uri", 0, $exception);
        } catch (\Throwable $exception) {
            $this->logger->error("Failed to retrieve jwk contents from jwk_uri and unknown error occurred", ['exception' => $exception, 'jwk_uri' => $jwk_uri]);
            throw new JWKValidatorException("failed to retrieve jwk contents from jwk_uri", 0, $exception);
        }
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
