<?php

/**
 * Isolated tests for picking a verification key out of a JSON Web Key Set.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect\JWT;

use GuzzleHttp\Psr7\Response;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeySet;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JWKValidatorException;
use OpenEMR\Common\Utils\HttpUtils;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Tests\Support\Crypto\RsaTestKeyPair;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Log\NullLogger;

final class JsonWebKeySetSigningKeyTest extends TestCase
{
    private const KID = 'test-kid-1';
    private const OTHER_KID = 'test-kid-2';
    private const EC_KEY = ['kty' => 'EC', 'kid' => self::KID, 'crv' => 'P-256', 'x' => 'not-a-real-x', 'y' => 'not-a-real-y'];

    private static RsaTestKeyPair $keyPair;

    public static function setUpBeforeClass(): void
    {
        self::$keyPair = RsaTestKeyPair::generate();
    }

    public function testReturnsThePemOfTheKeyWithTheRequestedKidAndAlg(): void
    {
        $set = $this->keySet([$this->rsaKey(self::KID, ['alg' => 'RS384'])]);

        $pem = $set->getSigningKeyAsPem(self::KID, 'RS384');

        self::assertSame(self::$keyPair->publicKeyPem, $pem->contents());
    }

    public function testAcceptsAKeyWithoutAlg(): void
    {
        $set = $this->keySet([$this->rsaKey(self::KID)]);

        $pem = $set->getSigningKeyAsPem(self::KID, 'RS384');

        self::assertSame(self::$keyPair->publicKeyPem, $pem->contents());
    }

    public function testPicksTheKeyNamedByKidOutOfSeveral(): void
    {
        $other = RsaTestKeyPair::generate();
        $set = $this->keySet([
            ['kty' => 'RSA', 'kid' => self::OTHER_KID, 'n' => $other->modulus, 'e' => $other->exponent],
            $this->rsaKey(self::KID),
        ]);

        self::assertSame(self::$keyPair->publicKeyPem, $set->getSigningKeyAsPem(self::KID, 'RS384')->contents());
        self::assertSame($other->publicKeyPem, $set->getSigningKeyAsPem(self::OTHER_KID, 'RS384')->contents());
    }

    public function testResolvesAKeyFetchedFromTheJwksUri(): void
    {
        $httpClient = $this->createStub(ClientInterface::class);
        $httpClient->method('sendRequest')->willReturn(new Response(200, [], $this->jwksJson([$this->rsaKey(self::KID)])));
        $set = new JsonWebKeySet($httpClient, 'https://client.example/jwks.json', null, new NullLogger());

        $pem = $set->getSigningKeyAsPem(self::KID, 'RS384');

        self::assertSame(self::$keyPair->publicKeyPem, $pem->contents());
    }

    public function testRejectsAnUnknownKid(): void
    {
        $set = $this->keySet([$this->rsaKey(self::KID)]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('No signing key found for the requested kid');
        $set->getSigningKeyAsPem(self::OTHER_KID, 'RS384');
    }

    public function testRejectsAKeyThatDeclaresAnotherAlg(): void
    {
        $set = $this->keySet([$this->rsaKey(self::KID, ['alg' => 'RS256'])]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('No signing key found for the requested kid');
        $set->getSigningKeyAsPem(self::KID, 'RS384');
    }

    public function testAcceptsAKeyWhoseKeyOpsListVerify(): void
    {
        $set = $this->keySet([$this->rsaKey(self::KID, ['use' => 'sig', 'key_ops' => ['verify']])]);

        $pem = $set->getSigningKeyAsPem(self::KID, 'RS384');

        self::assertSame(self::$keyPair->publicKeyPem, $pem->contents());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unselectableMetadataProvider(): array
    {
        return [
            'use for encryption' => [['use' => 'enc']],
            'numeric use' => [['use' => 1]],
            'null use' => [['use' => null]],
            'null alg' => [['alg' => null]],
            'key_ops without verify' => [['key_ops' => ['encrypt']]],
            'key_ops not a list' => [['key_ops' => 'verify']],
            'key_ops with a non-string entry' => [['key_ops' => ['verify', 7]]],
            'key_ops with a duplicate entry' => [['key_ops' => ['verify', 'verify']]],
            'key_ops as an object' => [['key_ops' => ['op' => 'verify']]],
        ];
    }

    /**
     * A present "use", "alg" or "key_ops" must permit verification; only an absent one is a wildcard.
     *
     * @param array<string, mixed> $metadata
     */
    #[DataProvider('unselectableMetadataProvider')]
    public function testKeyWhoseMetadataForbidsVerificationIsNotSelected(array $metadata): void
    {
        $set = $this->keySet([$this->rsaKey(self::OTHER_KID), $this->rsaKey(self::KID, $metadata)]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('No signing key found for the requested kid');
        $set->getSigningKeyAsPem(self::KID, 'RS384');
    }

    public function testSkipsANonRsaKeyThatSharesTheKid(): void
    {
        $set = $this->keySet([self::EC_KEY, $this->rsaKey(self::KID)]);

        $pem = $set->getSigningKeyAsPem(self::KID, 'RS384');

        self::assertSame(self::$keyPair->publicKeyPem, $pem->contents());
    }

    public function testRejectsAnRsaKeyShorterThanTheMinimum(): void
    {
        $short = RsaTestKeyPair::generate(1024);
        $set = $this->keySet([['kty' => 'RSA', 'kid' => self::KID, 'n' => $short->modulus, 'e' => $short->exponent]]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('RSA JWK modulus is 1024 bits; at least 2048 bits are required');
        $set->getSigningKeyAsPem(self::KID, 'RS384');
    }

    public function testRejectsAnRsaKeyMissingItsModulus(): void
    {
        $set = $this->keySet([['kty' => 'RSA', 'kid' => self::KID, 'e' => self::$keyPair->exponent]]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('RSA JWK missing "n" or "e" parameter');
        $set->getSigningKeyAsPem(self::KID, 'RS384');
    }

    public function testRejectsAModulusThatIsNotBase64Url(): void
    {
        $set = $this->keySet([['kty' => 'RSA', 'kid' => self::KID, 'n' => '***not-base64url***', 'e' => self::$keyPair->exponent]]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('Invalid base64url encoding in RSA JWK parameters');
        $set->getSigningKeyAsPem(self::KID, 'RS384');
    }

    public function testRejectsEmptyKeyParameters(): void
    {
        $set = $this->keySet([['kty' => 'RSA', 'kid' => self::KID, 'n' => '', 'e' => '']]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('RSA JWK parameters decoded to empty bytes');
        $set->getSigningKeyAsPem(self::KID, 'RS384');
    }

    public function testRejectsAModulusLargerThanTheCap(): void
    {
        $n = HttpUtils::base64url_encode(str_repeat(chr(0xFF), JsonWebKeySet::MAX_RSA_MODULUS_BYTES + 1));
        $set = $this->keySet([['kty' => 'RSA', 'kid' => self::KID, 'n' => $n, 'e' => self::$keyPair->exponent]]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('RSA JWK parameters exceed permitted size');
        $set->getSigningKeyAsPem(self::KID, 'RS384');
    }

    public function testRejectsAnExponentLargerThanTheCap(): void
    {
        $e = HttpUtils::base64url_encode(str_repeat(chr(0x01), JsonWebKeySet::MAX_RSA_EXPONENT_BYTES + 1));
        $set = $this->keySet([['kty' => 'RSA', 'kid' => self::KID, 'n' => self::$keyPair->modulus, 'e' => $e]]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('RSA JWK parameters exceed permitted size');
        $set->getSigningKeyAsPem(self::KID, 'RS384');
    }

    public function testIgnoresEntriesThatAreNotObjects(): void
    {
        $set = $this->keySet(['not-a-key', 42, $this->rsaKey(self::KID)]);

        $pem = $set->getSigningKeyAsPem(self::KID, 'RS384');

        self::assertSame(self::$keyPair->publicKeyPem, $pem->contents());
    }

    public function testSoleSigningKeyResolvesAKeyWithoutKid(): void
    {
        $set = $this->keySet([['kty' => 'RSA', 'n' => self::$keyPair->modulus, 'e' => self::$keyPair->exponent]]);

        $pem = $set->getSoleSigningKeyAsPem('RS384');

        self::assertSame(self::$keyPair->publicKeyPem, $pem->contents());
    }

    public function testSoleSigningKeySkipsKeysThatCannotVerify(): void
    {
        $set = $this->keySet([
            $this->rsaKey(self::OTHER_KID, ['use' => 'enc']),
            $this->rsaKey('other-alg', ['alg' => 'RS256']),
            self::EC_KEY,
            $this->rsaKey(self::KID, ['alg' => 'RS384']),
        ]);

        $pem = $set->getSoleSigningKeyAsPem('RS384');

        self::assertSame(self::$keyPair->publicKeyPem, $pem->contents());
    }

    public function testSoleSigningKeyRejectsASetWithTwoUsableKeys(): void
    {
        $set = $this->keySet([$this->rsaKey(self::KID), $this->rsaKey(self::OTHER_KID)]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('JWT has no kid and the JWKS does not hold exactly one usable signing key');
        $set->getSoleSigningKeyAsPem('RS384');
    }

    public function testSoleSigningKeyRejectsASetWhoseOnlyKeyDeclaresAnotherAlg(): void
    {
        $set = $this->keySet([$this->rsaKey(self::KID, ['alg' => 'RS256'])]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('JWT has no kid and the JWKS does not hold exactly one usable signing key');
        $set->getSoleSigningKeyAsPem('RS384');
    }

    /**
     * @param array<string, mixed> $extra Additional JWK members (alg, use, key_ops).
     * @return array<string, mixed>
     */
    private function rsaKey(string $kid, array $extra = []): array
    {
        return ['kty' => 'RSA', 'kid' => $kid, 'n' => self::$keyPair->modulus, 'e' => self::$keyPair->exponent, ...$extra];
    }

    /**
     * @param list<mixed> $keys
     */
    private function jwksJson(array $keys): string
    {
        return Json::encode(['keys' => $keys]);
    }

    /**
     * @param list<mixed> $keys
     */
    private function keySet(array $keys): JsonWebKeySet
    {
        return new JsonWebKeySet($this->createStub(ClientInterface::class), null, $this->jwksJson($keys), new NullLogger());
    }
}
