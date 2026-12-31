<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect;

use Composer\Pcre\Preg;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeySet;
use OpenEMR\Common\Http\SsrfSafeUrlValidator;
use ParagonIE\ConstantTime\Base64UrlSafe;
use phpseclib3\Crypt\EC\Curves\secp256k1;
use phpseclib3\Crypt\EC\Curves\secp256r1;
use phpseclib3\Crypt\EC\Curves\secp384r1;
use phpseclib3\Crypt\EC\Curves\secp521r1;
use phpseclib3\Math\BigInteger;

final readonly class ClientConnectionSettings
{
    public function __construct(
        public string $redirectUri,
        public string $launchUri,
        public string $jwksUri,
        public string $jwks,
    ) {
    }

    public static function fromClient(ClientEntity $client): self
    {
        $redirect = $client->getRedirectUri();
        return new self(
            is_array($redirect) ? implode('|', $redirect) : $redirect,
            $client->getLaunchUri(),
            $client->getJwksUri() ?? '',
            $client->getJwks() ?? '',
        );
    }

    public function version(): string
    {
        return hash('sha256', serialize($this));
    }

    public function hasKeys(): bool
    {
        return $this->jwksUri !== '' || $this->jwks !== '';
    }

    public function hasValidRedirects(): bool
    {
        foreach (explode('|', $this->redirectUri) as $uri) {
            if (!self::isValidBrowserUri($uri, isRedirect: true)) {
                return false;
            }
        }
        return true;
    }

    public function hasValidLaunchUri(): bool
    {
        return $this->launchUri === '' || self::isValidBrowserUri($this->launchUri);
    }

    private static function isValidBrowserUri(string $uri, bool $isRedirect = false): bool
    {
        if (Preg::match('/[\x00-\x20\x7f]/', $uri) !== 0 || str_contains($uri, chr(92))) {
            return false;
        }
        $parts = parse_url($uri);
        if ($parts === false || !isset($parts['scheme']) || isset($parts['fragment']) || isset($parts['user'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host'] ?? '');

        return match ($scheme) {
            'https' => self::isValidHost($host),
            'http' => self::isValidHost($host) && (!$isRedirect || self::isLoopbackHost($host)),
            default => $isRedirect && str_contains($scheme, '.'),
        };
    }

    /**
     * parse_url() accepts hosts that browsers refuse, such as "[:::1]".
     */
    private static function isValidHost(string $host): bool
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        // Browsers decode domain names before checking forbidden characters.
        // A remaining percent sign indicates a malformed escape or an encoded percent.
        $domain = rawurldecode($host);
        return $domain !== ''
            && mb_check_encoding($domain, 'UTF-8')
            && Preg::match('/[\x00-\x20\x7f]/', $domain) === 0
            && strpbrk($domain, '#%/:<>?@[\\]^|') === false;

    }

    private static function isLoopbackHost(string $host): bool
    {
        return $host === 'localhost'
            || $host === '[::1]'
            || (str_starts_with($host, '127.') && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false);
    }

    public function hasValidJwksUri(): bool
    {
        return $this->jwksUri === '' || (new SsrfSafeUrlValidator(['https']))->validate($this->jwksUri) === null;
    }

    public function hasValidJwks(): bool
    {
        if ($this->jwks === '') {
            return true;
        }
        if (!JsonWebKeySet::hasVerificationKey($this->jwks, 'RS384')) {
            return false;
        }

        $set = json_decode($this->jwks);
        if (!$set instanceof \stdClass || !is_array($set->keys ?? null)) {
            return false;
        }
        foreach ($set->keys as $key) {
            if (!$key instanceof \stdClass || !self::isValidPublicKey($key)) {
                return false;
            }
        }
        return true;
    }

    private static function isValidPublicKey(\stdClass $key): bool
    {
        // Inline JWKS may contain only public key material.
        foreach (['d', 'k', 'p', 'q', 'dp', 'dq', 'qi', 'oth'] as $privateParameter) {
            if (property_exists($key, $privateParameter)) {
                return false;
            }
        }

        return match ($key->kty ?? null) {
            'RSA' => self::isValidRsaParameter($key->n ?? null) && self::isValidRsaParameter($key->e ?? null),
            'EC' => self::hasValidEcPoint($key),
            'OKP' => self::hasValidOkpCoordinate($key),
            default => false,
        };
    }

    private static function hasValidEcPoint(\stdClass $key): bool
    {
        [$curve, $length] = match ($key->crv ?? null) {
            'P-256' => [new secp256r1(), 32],
            'P-384' => [new secp384r1(), 48],
            'P-521' => [new secp521r1(), 66],
            'secp256k1' => [new secp256k1(), 32],
            default => [null, 0],
        };
        $x = self::decodeBase64Url($key->x ?? null);
        $y = self::decodeBase64Url($key->y ?? null);
        if ($curve === null || $x === null || $y === null || strlen($x) !== $length || strlen($y) !== $length) {
            return false;
        }

        $xValue = new BigInteger($x, 256);
        $yValue = new BigInteger($y, 256);
        $modulus = $curve->getModulo();
        if ($xValue->compare($modulus) >= 0 || $yValue->compare($modulus) >= 0) {
            return false;
        }

        return $curve->verifyPoint([$curve->convertInteger($xValue), $curve->convertInteger($yValue)]);
    }

    private static function hasValidOkpCoordinate(\stdClass $key): bool
    {
        $length = match ($key->crv ?? null) {
            'Ed25519', 'X25519' => 32,
            'Ed448' => 57,
            'X448' => 56,
            default => 0,
        };
        $x = self::decodeBase64Url($key->x ?? null);
        return $x !== null && strlen($x) === $length;
    }

    private static function isValidRsaParameter(mixed $value): bool
    {
        $decoded = self::decodeBase64Url($value);
        // Both the modulus and the public exponent are odd integers greater than one.
        return $decoded !== null && $decoded[0] !== "\0" && $decoded !== "\1" && (ord($decoded[-1]) & 1) === 1;
    }

    private static function decodeBase64Url(mixed $value): ?string
    {
        if (!is_string($value) || Preg::match('/\A[A-Za-z0-9_-]+\z/', $value) !== 1) {
            return null;
        }
        try {
            $decoded = Base64UrlSafe::decode($value);
        } catch (\RangeException) {
            return null;
        }
        if (Base64UrlSafe::encodeUnpadded($decoded) !== $value) {
            return null;
        }
        return $decoded;
    }
}
