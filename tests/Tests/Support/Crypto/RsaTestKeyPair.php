<?php

/**
 * A freshly generated RSA key pair for tests, with typed fields.
 *
 * phpseclib types its key export methods as mixed, and the openssl_*
 * functions return false on failure. This helper does the generation
 * and narrowing in one place, so tests get honest non-empty strings.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Support\Crypto;

use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\RSA\PublicKey;
use phpseclib3\Math\BigInteger;

final readonly class RsaTestKeyPair
{
    /**
     * @param non-empty-string $privateKeyPem PKCS#8 PEM.
     * @param non-empty-string $publicKeyPem  PKCS#8 (SubjectPublicKeyInfo) PEM.
     * @param non-empty-string $modulus       Base64url-encoded modulus, the JWK `n` member.
     * @param non-empty-string $exponent      Base64url-encoded public exponent, the JWK `e` member.
     */
    private function __construct(
        public string $privateKeyPem,
        public string $publicKeyPem,
        public string $modulus,
        public string $exponent,
    ) {
    }

    /**
     * @throws \LogicException When phpseclib returns something other than the documented key shapes.
     */
    public static function generate(int $bits = 2048): self
    {
        $privateKey = RSA::createKey($bits);
        $publicKey = $privateKey->getPublicKey();
        if (!$publicKey instanceof PublicKey) {
            throw new \LogicException('phpseclib did not return an RSA public key');
        }

        $raw = $publicKey->toString('Raw');
        if (!is_array($raw)) {
            throw new \LogicException('phpseclib did not export the raw RSA components');
        }
        $modulus = $raw['n'] ?? null;
        $exponent = $raw['e'] ?? null;
        if (!$modulus instanceof BigInteger || !$exponent instanceof BigInteger) {
            throw new \LogicException('phpseclib did not export the raw RSA components');
        }

        return new self(
            self::nonEmptyString($privateKey->toString('PKCS8'), 'private key PEM'),
            self::nonEmptyString($publicKey->toString('PKCS8'), 'public key PEM'),
            self::nonEmptyString(self::base64UrlEncode($modulus->toBytes()), 'modulus'),
            self::nonEmptyString(self::base64UrlEncode($exponent->toBytes()), 'exponent'),
        );
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * @return non-empty-string
     * @throws \LogicException When $value is not a non-empty string.
     */
    private static function nonEmptyString(mixed $value, string $what): string
    {
        if (!is_string($value) || $value === '') {
            throw new \LogicException('phpseclib returned an empty or non-string ' . $what);
        }
        return $value;
    }
}
