<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect\JWT;

use GuzzleHttp\Psr7\Response;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeySet;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JWKValidatorException;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Tests\Support\Crypto\RsaTestKeyPair;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

final class JsonWebKeySetSigningKeyTest extends TestCase
{
    private const JWKS_URI = 'https://accounts.example.com/jwks';
    private const KID = 'test-kid-1';
    private const ROTATED_KID = 'rotated-kid-2';
    private const EC_KEY = ['kty' => 'EC', 'kid' => self::KID, 'crv' => 'P-256', 'x' => 'not-a-real-x', 'y' => 'not-a-real-y'];

    private QueueingHttpClient $httpClient;

    /** @var array{n: string, e: string} */
    private array $jwkComponents;

    protected function setUp(): void
    {
        $keyPair = RsaTestKeyPair::generate();
        $this->jwkComponents = ['n' => $keyPair->modulus, 'e' => $keyPair->exponent];

        $this->httpClient = new QueueingHttpClient();
    }

    /**
     * @param non-empty-string $kid
     * @param array<string, mixed> $extra Additional JWK fields to merge (alg, use, etc.).
     * @return non-empty-string
     */
    private function jwksJson(string $kid, array $extra = []): string
    {
        $key = array_merge([
            'kty' => 'RSA',
            'kid' => $kid,
            'n' => $this->jwkComponents['n'],
            'e' => $this->jwkComponents['e'],
        ], $extra);

        $json = Json::encode(['keys' => [$key]]);
        self::assertNotEmpty($json);
        return $json;
    }

    public function testReturnsInMemoryPemForMatchingKidAndAlg(): void
    {
        $this->httpClient->setNextResponse(200, $this->jwksJson(self::KID, ['alg' => 'RS256']));
        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        $pem = $set->getSigningKeyAsPem(self::KID, 'RS256');

        self::assertStringContainsString('-----BEGIN PUBLIC KEY-----', $pem->contents());
    }

    public function testAcceptsJwkWithoutAlgField(): void
    {
        // JWK lacking "alg" — caller supplies the algorithm from the token header.
        $this->httpClient->setNextResponse(200, $this->jwksJson(self::KID));
        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        $pem = $set->getSigningKeyAsPem(self::KID, 'RS256');

        self::assertStringContainsString('-----BEGIN PUBLIC KEY-----', $pem->contents());
    }

    public function testRejectsJwkWithMismatchedAlg(): void
    {
        $this->httpClient->setNextResponse(200, $this->jwksJson(self::KID, ['alg' => 'RS512']));
        $this->httpClient->setNextResponse(200, $this->jwksJson(self::KID, ['alg' => 'RS512']));
        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('No signing key found for the requested kid');
        $set->getSigningKeyAsPem(self::KID, 'RS256');
    }

    public function testRejectsJwksWhoseOnlyKeyIsForEncryption(): void
    {
        $this->httpClient->setNextResponse(200, $this->jwksJson(self::KID, ['use' => 'enc']));

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('Malformed JWKS: no key usable for signature verification');
        new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());
    }

    public function testRejectsJwksWhoseOnlyKeyIsEmpty(): void
    {
        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('Malformed JWKS: no key usable for signature verification');
        new JsonWebKeySet($this->httpClient, null, '{"keys":[{}]}', new NullLogger());
    }

    public function testRejectsInlineJwksOverTheSizeLimit(): void
    {
        $padding = str_repeat('x', JsonWebKeySet::MAX_JWKS_BYTES);
        $jwks = Json::encode(['keys' => [['kty' => 'RSA', 'kid' => self::KID, 'n' => 'x', 'e' => 'AQAB', 'x5u' => $padding]]]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('JWKS document too large');
        new JsonWebKeySet($this->httpClient, null, $jwks, new NullLogger());
    }

    public function testAcceptsJwkWhoseKeyOpsListsVerify(): void
    {
        $this->httpClient->setNextResponse(200, $this->jwksJson(self::KID, ['key_ops' => ['verify']]));
        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        $pem = $set->getSigningKeyAsPem(self::KID, 'RS256');

        self::assertStringContainsString('-----BEGIN PUBLIC KEY-----', $pem->contents());
    }

    public function testRejectsRsaKeyShorterThanTheMinimum(): void
    {
        $short = RsaTestKeyPair::generate(1024);
        $jwks = Json::encode(['keys' => [['kty' => 'RSA', 'kid' => self::KID, 'n' => $short->modulus, 'e' => $short->exponent]]]);
        $set = new JsonWebKeySet($this->httpClient, null, $jwks, new NullLogger());

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('RSA JWK modulus is 1024 bits; at least 2048 bits are required');
        $set->getSigningKeyAsPem(self::KID, 'RS384');
    }

    public function testSoleSigningKeyResolvesAKeyWithoutKid(): void
    {
        $jwks = Json::encode(['keys' => [['kty' => 'RSA', ...$this->jwkComponents]]]);
        $set = new JsonWebKeySet($this->httpClient, null, $jwks, new NullLogger());

        $pem = $set->getSoleSigningKeyAsPem('RS384');

        self::assertStringContainsString('-----BEGIN PUBLIC KEY-----', $pem->contents());
    }

    public function testSoleSigningKeySkipsKeysThatCannotVerify(): void
    {
        $jwks = Json::encode(['keys' => [
            ['kty' => 'RSA', 'kid' => self::ROTATED_KID, 'use' => 'enc', ...$this->jwkComponents],
            ['kty' => 'RSA', 'kid' => 'other-alg', 'alg' => 'RS256', ...$this->jwkComponents],
            self::EC_KEY,
            ['kty' => 'RSA', 'kid' => self::KID, 'alg' => 'RS384', ...$this->jwkComponents],
        ]]);
        $set = new JsonWebKeySet($this->httpClient, null, $jwks, new NullLogger());

        $pem = $set->getSoleSigningKeyAsPem('RS384');

        self::assertStringContainsString('-----BEGIN PUBLIC KEY-----', $pem->contents());
    }

    public function testSoleSigningKeyRejectsASetWithTwoUsableKeys(): void
    {
        $jwks = Json::encode(['keys' => [
            ['kty' => 'RSA', 'kid' => self::KID, ...$this->jwkComponents],
            ['kty' => 'RSA', 'kid' => self::ROTATED_KID, ...$this->jwkComponents],
        ]]);
        $set = new JsonWebKeySet($this->httpClient, null, $jwks, new NullLogger());

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('JWT has no kid and the JWKS does not hold exactly one usable signing key');
        $set->getSoleSigningKeyAsPem('RS384');
    }

    public function testSoleSigningKeyRejectsASetWhoseOnlyKeyDeclaresAnotherAlg(): void
    {
        $set = new JsonWebKeySet($this->httpClient, null, $this->jwksJson(self::KID, ['alg' => 'RS256']), new NullLogger());

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('JWT has no kid and the JWKS does not hold exactly one usable signing key');
        $set->getSoleSigningKeyAsPem('RS384');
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
    public function testJwkWithMetadataThatDoesNotPermitVerificationIsNotSelected(array $metadata): void
    {
        $jwks = Json::encode(['keys' => [
            ['kty' => 'RSA', 'kid' => self::ROTATED_KID, ...$this->jwkComponents],
            ['kty' => 'RSA', 'kid' => self::KID, ...$this->jwkComponents, ...$metadata],
        ]]);
        $this->httpClient->setNextResponse(200, $jwks);
        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('No signing key found for the requested kid');
        $set->getSigningKeyAsPem(self::KID, 'RS256');
    }

    public function testRotationRefetchFindsNewKidAfterRefresh(): void
    {
        // The first instance fetches KID only and caches it. The second loads that
        // cached set, misses ROTATED_KID, and refreshes to find it.
        // The rotated key is a different keypair, so the returned PEM must
        // verify its signature to show the refresh returned the new key.
        $rotated = RsaTestKeyPair::generate();
        $cache = new Psr16Cache(new ArrayAdapter());
        $this->httpClient->setNextResponse(200, $this->jwksJson(self::KID));
        new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $cache);

        $rotatedJson = Json::encode([
            'keys' => [
                [
                    'kty' => 'RSA',
                    'kid' => self::KID,
                    'n' => $this->jwkComponents['n'],
                    'e' => $this->jwkComponents['e'],
                ],
                [
                    'kty' => 'RSA',
                    'kid' => self::ROTATED_KID,
                    'n' => $rotated->modulus,
                    'e' => $rotated->exponent,
                ],
            ],
        ]);
        $this->httpClient->setNextResponse(200, $rotatedJson);

        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $cache);

        $pem = $set->getSigningKeyAsPem(self::ROTATED_KID, 'RS256');

        self::assertTrue(openssl_sign('rotation', $signature, $rotated->privateKeyPem, OPENSSL_ALGO_SHA256));
        self::assertIsString($signature);
        self::assertSame(1, openssl_verify('rotation', $signature, $pem->contents(), OPENSSL_ALGO_SHA256));
        self::assertSame(2, $this->httpClient->getRequestCount(), 'Should refetch once on kid miss');
    }

    public function testThrowsWhenKidStillMissingAfterRefresh(): void
    {
        $cache = new Psr16Cache(new ArrayAdapter());
        $this->httpClient->setNextResponse(200, $this->jwksJson(self::KID));
        new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $cache);
        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $cache);

        try {
            $set->getSigningKeyAsPem('unknown-kid', 'RS256');
            self::fail('Expected JWKValidatorException for an unknown kid');
        } catch (JWKValidatorException $exception) {
            self::assertSame('No signing key found for the requested kid', $exception->getMessage());
        }
        self::assertSame(2, $this->httpClient->getRequestCount(), 'Should refetch once on kid miss');
    }

    public function testFreshlyFetchedSetDoesNotRefetchForUnknownKid(): void
    {
        // Without a cache the constructor has just fetched the set, so a refetch
        // would return the same document; an unknown kid must not cause one.
        $this->httpClient->setNextResponse(200, $this->jwksJson(self::KID));
        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        try {
            $set->getSigningKeyAsPem('unknown-kid', 'RS256');
            self::fail('Expected JWKValidatorException for an unknown kid');
        } catch (JWKValidatorException) {
            self::assertSame(1, $this->httpClient->getRequestCount());
        }
    }

    public function testUnknownKidsRefreshAtMostOncePerCooldown(): void
    {
        // The kid comes from an unverified token header, so a stream of
        // unknown kids must not turn into a stream of JWKS fetches.
        $cache = new Psr16Cache(new ArrayAdapter());
        $this->httpClient->setNextResponse(200, $this->jwksJson(self::KID));
        new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $cache);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $cache);
            try {
                $set->getSigningKeyAsPem('attacker-kid-' . $attempt, 'RS256');
                self::fail('Expected JWKValidatorException for an unknown kid');
            } catch (JWKValidatorException) {
                // Expected: every attempt fails closed.
            }
        }

        self::assertSame(2, $this->httpClient->getRequestCount(), 'One initial fetch and one refresh');
    }

    /**
     * @return array<string, array{CooldownFault}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function cooldownFaultProvider(): array
    {
        return [
            'cooldown read throws' => [CooldownFault::ReadThrows],
            'cooldown write returns false' => [CooldownFault::WriteReturnsFalse],
        ];
    }

    #[DataProvider('cooldownFaultProvider')]
    public function testRefreshSkippedWhenCooldownCannotBeRecorded(CooldownFault $fault): void
    {
        $inner = new Psr16Cache(new ArrayAdapter());
        $this->httpClient->setNextResponse(200, $this->jwksJson(self::KID));
        new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $inner);

        $set = new JsonWebKeySet(
            $this->httpClient,
            self::JWKS_URI,
            null,
            new NullLogger(),
            new CooldownFailingCache($inner, $fault),
        );

        try {
            $set->getSigningKeyAsPem('unknown-kid', 'RS256');
            self::fail('Expected JWKValidatorException for an unknown kid');
        } catch (JWKValidatorException) {
            self::assertSame(1, $this->httpClient->getRequestCount(), 'No refresh without a recorded cooldown');
        }
    }

    public function testRejectsJwksWithOnlyNonRsaKeys(): void
    {
        $this->httpClient->setNextResponse(200, Json::encode(['keys' => [self::EC_KEY]]));

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('Malformed JWKS: no key usable for signature verification');
        new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());
    }

    public function testSkipsNonRsaKeyThatSharesTheKid(): void
    {
        $jwks = Json::encode(['keys' => [
            self::EC_KEY,
            ['kty' => 'RSA', 'kid' => self::KID, ...$this->jwkComponents],
        ]]);
        $this->httpClient->setNextResponse(200, $jwks);
        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        $pem = $set->getSigningKeyAsPem(self::KID, 'RS256');

        self::assertStringContainsString('-----BEGIN PUBLIC KEY-----', $pem->contents());
    }

    public function testRejectsRsaJwkMissingModulusOrExponent(): void
    {
        $jwksJson = Json::encode([
            'keys' => [[
                'kty' => 'RSA',
                'kid' => self::KID,
                // n and e deliberately omitted
            ]],
        ]);
        $this->httpClient->setNextResponse(200, $jwksJson);

        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('RSA JWK missing "n" or "e" parameter');
        $set->getSigningKeyAsPem(self::KID, 'RS256');
    }

    /**
     * CWE-248 regression. JWK `n`/`e` go through
     * `HttpUtils::base64url_decode`, which delegates to
     * ParagonIE's `Base64UrlSafe::decode` — that library throws
     * `RangeException` on malformed input. Pre-fix the raw
     * exception propagated up through callers that only
     * catch `JWKValidatorException` and surfaced as a 500.
     * Post-fix the decode is wrapped, and the throw is remapped to
     * `JWKValidatorException` so upstream callers fail closed with
     * the standard invalid-token path.
     */
    public function testRejectsRsaJwkWithMalformedBase64UrlModulus(): void
    {
        // `***` contains characters outside the base64url alphabet
        // (`A-Z a-z 0-9 - _`), so ParagonIE rejects it.
        $jwksJson = Json::encode([
            'keys' => [[
                'kty' => 'RSA',
                'kid' => self::KID,
                'n' => '***not-base64url***',
                'e' => $this->jwkComponents['e'],
            ]],
        ]);
        $this->httpClient->setNextResponse(200, $jwksJson);

        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('Invalid base64url encoding in RSA JWK parameters');
        $set->getSigningKeyAsPem(self::KID, 'RS256');
    }

    /**
     * Defensive companion to the malformed-base64url case: once the
     * decode succeeds, we also reject empty-byte results. ParagonIE
     * accepts a zero-length encoded string as a valid empty decode;
     * empty `n` and `e` would otherwise feed a zero-byte BigInteger
     * into phpseclib's PublicKeyLoader and produce undefined
     * downstream behavior. The new gate fails closed before that.
     */
    public function testRejectsRsaJwkWithEmptyDecodedComponents(): void
    {
        // Empty string is valid base64url (decodes to empty bytes).
        // We must reject this explicitly rather than letting it
        // through to BigInteger.
        $jwksJson = Json::encode([
            'keys' => [[
                'kty' => 'RSA',
                'kid' => self::KID,
                'n' => '',
                'e' => '',
            ]],
        ]);
        $this->httpClient->setNextResponse(200, $jwksJson);

        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        $this->expectException(JWKValidatorException::class);
        // Either the missing-parameter check or the empty-bytes
        // check (depending on how `is_string` + truthy treats
        // ''); both should produce JWKValidatorException, never
        // crash with a Throwable from the decoder.
        $set->getSigningKeyAsPem(self::KID, 'RS256');
    }

    public function testRefreshOnInlineJwksIsNoOp(): void
    {
        $set = new JsonWebKeySet($this->httpClient, null, $this->jwksJson(self::KID, ['alg' => 'RS256']), new NullLogger());

        // Inline-JWKS construction must not touch HTTP at all.
        self::assertSame(0, $this->httpClient->getRequestCount());

        $set->refresh();

        // refresh() is a no-op when there's no URI — still zero HTTP requests.
        self::assertSame(0, $this->httpClient->getRequestCount());

        // getSigningKeyAsPem should still work against the inline JWKS.
        $pem = $set->getSigningKeyAsPem(self::KID, 'RS256');
        self::assertStringContainsString('-----BEGIN PUBLIC KEY-----', $pem->contents());
    }

    /**
     * CWE-248 regression. Before the fix,
     * json_decode of malformed content returned null and the
     * property_exists($jwks, 'keys') call hit PHP 8's TypeError
     * ("argument must be of type object|string, null given") — which
     * downstream catches don't handle, leaking as an unhandled fatal.
     * Now the constructor throws JWKValidatorException, which the
     * existing JWTClientAuthenticationService catch translates to invalid_client / token-validation-failed.
     */
    public function testRejectsMalformedJsonInJwksContent(): void
    {
        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('Malformed JWKS: invalid JSON');

        new JsonWebKeySet($this->httpClient, null, 'not json at all', new NullLogger());
    }

    public function testRejectsJwksDocumentWithoutKeysProperty(): void
    {
        // Valid JSON object but no `keys` field. Catches IdP responses
        // that return an envelope or error shape instead of JWKS.
        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('Malformed JWKS: missing or invalid keys');

        new JsonWebKeySet($this->httpClient, null, '{"foo": "bar"}', new NullLogger());
    }

    public function testRejectsJwksDocumentWithNonArrayKeysProperty(): void
    {
        // `keys` exists but isn't an array. Without this check, extractKeys()
        // would silently return an empty list and the bad shape would only
        // surface much later as "no signing key found for kid".
        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('Malformed JWKS: missing or invalid keys');

        new JsonWebKeySet($this->httpClient, null, '{"keys": "not_an_array"}', new NullLogger());
    }

    public function testRejectsJwksDocumentWithEmptyKeysArray(): void
    {
        // Same shape problem as above but with an actual array — empty.
        // Fail closed at construction so the broken state doesn't propagate.
        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('Malformed JWKS: no valid keys');

        new JsonWebKeySet($this->httpClient, null, '{"keys": []}', new NullLogger());
    }

    /**
     * CWE-400 regression. Server is honest
     * about the body size via Content-Length — bail before touching the
     * stream so a hostile endpoint can't drive memory exhaustion just by
     * advertising a huge response.
     */
    public function testRejectsJwksBodyAdvertisingHugeContentLength(): void
    {
        $this->httpClient->setNextResponse(200, '{}', ['Content-Length' => '9999999']);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('JWKS response too large (Content-Length');

        new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());
    }

    /**
     * Same finding, chunked / lying-server path: Content-Length absent or
     * misreported, but the actual body exceeds the cap. The streaming
     * read loop must detect overflow and fail closed.
     */
    public function testRejectsJwksBodyExceedingMaxBytesViaStreamRead(): void
    {
        // 300 KiB > 256 KiB cap. Body is just padding — never decoded as
        // JSON because the read loop bails first.
        $oversized = str_repeat('x', 300_000);
        $this->httpClient->setNextResponse(200, $oversized);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('JWKS response too large');

        new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());
    }

    /**
     * JWK cap: too many keys. Real-world JWKS documents publish 1-5;
     * 51 is pathological. Reject before iterating to bound cumulative
     * per-key parsing cost.
     */
    public function testRejectsJwksWithTooManyKeys(): void
    {
        // Synthetic dummy keys — content doesn't matter; the count check
        // runs before per-key extraction.
        $keys = [];
        for ($i = 0; $i < 51; $i++) {
            $keys[] = [
                'kty' => 'RSA',
                'kid' => 'key-' . $i,
                'n' => $this->jwkComponents['n'],
                'e' => $this->jwkComponents['e'],
            ];
        }
        $json = Json::encode(['keys' => $keys]);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('JWKS contains too many keys');

        new JsonWebKeySet($this->httpClient, null, $json, new NullLogger());
    }

    /**
     * JWK cap: RSA modulus exceeds permitted size. Caps the input
     * BEFORE phpseclib's BigInteger / PublicKeyLoader::load runs; both
     * scale poorly with input size.
     */
    public function testRejectsJwkWithOversizedRsaModulus(): void
    {
        // 2000 chars > 1366-char base64url cap (which corresponds to
        // 8192-bit RSA, well above the 4096-bit common ceiling).
        $oversizedN = str_repeat('A', 2000);
        $jwksJson = Json::encode([
            'keys' => [[
                'kty' => 'RSA',
                'kid' => self::KID,
                'n' => $oversizedN,
                'e' => $this->jwkComponents['e'],
            ]],
        ]);
        // Need two queued responses: rotation refetch fires on kid miss.
        $this->httpClient->setNextResponse(200, $jwksJson);
        $this->httpClient->setNextResponse(200, $jwksJson);

        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('RSA JWK parameters exceed permitted size');
        $set->getSigningKeyAsPem(self::KID, 'RS256');
    }

    /**
     * JWK cap: RSA exponent exceeds permitted size. Real exponents
     * are 3 bytes (65537); 100 base64url chars is pathological.
     */
    public function testRejectsJwkWithOversizedRsaExponent(): void
    {
        $oversizedE = str_repeat('A', 100); // > 44-char cap
        $jwksJson = Json::encode([
            'keys' => [[
                'kty' => 'RSA',
                'kid' => self::KID,
                'n' => $this->jwkComponents['n'],
                'e' => $oversizedE,
            ]],
        ]);
        $this->httpClient->setNextResponse(200, $jwksJson);
        $this->httpClient->setNextResponse(200, $jwksJson);

        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('RSA JWK parameters exceed permitted size');
        $set->getSigningKeyAsPem(self::KID, 'RS256');
    }
}

/**
 * Minimal PSR-18 fake that queues multiple responses — each sendRequest()
 * call returns the next queued response (or the last one if the queue is
 * drained). Needed for rotation tests that require a second distinct
 * response on refresh.
 *
 * @internal
 */
final class QueueingHttpClient implements ClientInterface
{
    /** @var list<array{int, string, array<string, string>}> */
    private array $responses = [];

    private int $requestCount = 0;

    /**
     * @param array<string, string> $extraHeaders Additional response headers
     *   merged with the default Content-Type. Used by size-cap tests that
     *   need to assert behavior under specific Content-Length values.
     */
    public function setNextResponse(int $statusCode, string $body, array $extraHeaders = []): void
    {
        $this->responses[] = [$statusCode, $body, $extraHeaders];
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requestCount++;
        $index = min($this->requestCount - 1, count($this->responses) - 1);
        if ($index < 0) {
            return new Response(200, [], '{}');
        }
        [$status, $body, $extraHeaders] = $this->responses[$index];
        $headers = array_merge(['Content-Type' => 'application/json'], $extraHeaders);
        return new Response($status, $headers, $body);
    }

    public function getRequestCount(): int
    {
        return $this->requestCount;
    }
}

/** The way CooldownFailingCache breaks the refresh cooldown. */
enum CooldownFault
{
    case ReadThrows;
    case WriteReturnsFalse;
}

/**
 * Delegates to a real cache but breaks the refresh cooldown, either by throwing
 * from has() or by reporting every set() as failed, while the cached key set still loads.
 */
final readonly class CooldownFailingCache implements CacheInterface
{
    public function __construct(private CacheInterface $inner, private CooldownFault $fault)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->inner->get($key, $default);
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        if ($this->fault === CooldownFault::WriteReturnsFalse) {
            return false;
        }
        return $this->inner->set($key, $value, $ttl);
    }

    public function delete(string $key): bool
    {
        return $this->inner->delete($key);
    }

    public function clear(): bool
    {
        return $this->inner->clear();
    }

    /**
     * @param iterable<string> $keys
     * @return iterable<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        return $this->inner->getMultiple($keys, $default);
    }

    /** @param iterable<mixed> $values */
    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
    {
        return $this->inner->setMultiple($values, $ttl);
    }

    /** @param iterable<string> $keys */
    public function deleteMultiple(iterable $keys): bool
    {
        return $this->inner->deleteMultiple($keys);
    }

    public function has(string $key): bool
    {
        if ($this->fault === CooldownFault::ReadThrows) {
            throw new \RuntimeException('cache has() unavailable');
        }
        return $this->inner->has($key);
    }
}
