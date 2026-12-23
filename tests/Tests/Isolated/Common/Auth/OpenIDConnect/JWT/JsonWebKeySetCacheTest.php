<?php

/**
 * Isolated tests for JsonWebKeySet's cache of fetched key sets and its unknown-kid refetch.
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
use OpenEMR\Common\Utils\Json;
use OpenEMR\Services\Cache\CacheClaimStore;
use OpenEMR\Services\Cache\ClaimStoreInterface;
use OpenEMR\Tests\Support\Crypto\RsaTestKeyPair;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Cache\Psr16Cache;

final class JsonWebKeySetCacheTest extends TestCase
{
    private const JWKS_URI = 'https://client.example/jwks.json';
    private const KID = 'current-key';
    private const ROTATED_KID = 'rotated-in-key';

    private static RsaTestKeyPair $keyPair;
    private static RsaTestKeyPair $rotatedKeyPair;

    /** @var list<ResponseInterface> */
    private array $responses = [];
    private int $requestCount = 0;
    private ArrayAdapter $pool;
    private Psr16Cache $cache;

    public static function setUpBeforeClass(): void
    {
        self::$keyPair = RsaTestKeyPair::generate();
        self::$rotatedKeyPair = RsaTestKeyPair::generate();
    }

    protected function setUp(): void
    {
        // Unserialized storage lets the tests read back exactly what was cached.
        $this->pool = new ArrayAdapter(0, false);
        $this->cache = new Psr16Cache($this->pool);
    }

    public function testFetchesEveryTimeWithoutACache(): void
    {
        $this->respond(200, $this->jwksJson(self::KID), $this->jwksJson(self::KID));

        $this->uriSet(null);
        $this->uriSet(null);

        self::assertSame(2, $this->requestCount);
    }

    public function testCachesAFetchedSetForTheNextInstance(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));

        $first = $this->uriSet($this->cache);
        $second = $this->uriSet($this->cache);

        self::assertSame(1, $this->requestCount);
        self::assertSame($first->contents(), $second->contents());
        self::assertSame(self::$keyPair->publicKeyPem, $second->getSigningKeyAsPem(self::KID, 'RS384')->contents());
    }

    public function testRejectsAnErrorStatusWithoutCachingIt(): void
    {
        // The body is a valid key set on purpose: the status alone must reject it.
        $this->respond(503, $this->jwksJson(self::KID));

        $exception = $this->captureRejection(fn (): JsonWebKeySet => $this->uriSet($this->cache));

        self::assertSame('JWKS endpoint returned HTTP status 503', $exception->getMessage());
        self::assertSame([], $this->cachedValues());
    }

    public function testRejectsAnErrorStatusWithoutACache(): void
    {
        $this->respond(404, $this->jwksJson(self::KID));

        $exception = $this->captureRejection(fn (): JsonWebKeySet => $this->uriSet(null));

        self::assertSame('JWKS endpoint returned HTTP status 404', $exception->getMessage());
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unusableDocumentProvider(): array
    {
        return [
            'error page' => ['<html>Service Unavailable</html>', 'Malformed jwks missing keys property'],
            'empty key list' => ['{"keys":[]}', 'JWKS holds no key usable for signature verification'],
            'encryption key only' => [
                '{"keys":[{"kty":"RSA","kid":"k","use":"enc","n":"AQAB","e":"AQAB"}]}',
                'JWKS holds no key usable for signature verification',
            ],
        ];
    }

    #[DataProvider('unusableDocumentProvider')]
    public function testDoesNotCacheADocumentThatIsNotAUsableKeySet(string $body, string $message): void
    {
        $this->respond(200, $body);

        $exception = $this->captureRejection(fn (): JsonWebKeySet => $this->uriSet($this->cache));

        self::assertSame($message, $exception->getMessage());
        self::assertSame([], $this->cachedValues());
    }

    public function testDoesNotCacheASetWhoseKeysDoNotConvertToPublicKeys(): void
    {
        // The kid matches, so a cached copy would never refetch: every lookup would fail until the entry expired.
        $noKeyMaterial = '{"keys":[{"kty":"RSA","kid":"' . self::KID . '"}]}';
        $this->respond(200, $noKeyMaterial, $this->jwksJson(self::KID));

        $first = $this->uriSet($this->cache);
        $exception = $this->captureRejection(fn (): object => $first->getSigningKeyAsPem(self::KID, 'RS384'));
        self::assertSame('RSA JWK missing "n" or "e" parameter', $exception->getMessage());
        self::assertSame([], $this->cachedValues());

        $second = $this->uriSet($this->cache);
        self::assertSame(2, $this->requestCount);
        self::assertSame(self::$keyPair->publicKeyPem, $second->getSigningKeyAsPem(self::KID, 'RS384')->contents());
    }

    public function testCachesASetWhenAnyOfItsKeysConverts(): void
    {
        $content = Json::encode(['keys' => [
            ['kty' => 'RSA', 'kid' => 'no-key-material'],
            ['kty' => 'RSA', 'kid' => self::KID, 'n' => self::$keyPair->modulus, 'e' => self::$keyPair->exponent],
        ]]);
        $this->respond(200, $content);

        $this->uriSet($this->cache);

        self::assertSame([$content], array_values($this->cachedValues()));
    }

    #[DataProvider('unusableDocumentProvider')]
    public function testRejectsAnInlineDocumentThatIsNotAUsableKeySet(string $body, string $message): void
    {
        $exception = $this->captureRejection(
            fn (): JsonWebKeySet => new JsonWebKeySet($this->httpClient(), null, $body, new NullLogger()),
        );

        self::assertSame($message, $exception->getMessage());
    }

    public function testRejectsANonStringJwksUri(): void
    {
        $exception = $this->captureRejection(
            fn (): JsonWebKeySet => new JsonWebKeySet($this->httpClient(), ['not' => 'a uri'], null, new NullLogger()),
        );

        self::assertSame('jwks_uri is not a string', $exception->getMessage());
        self::assertSame(0, $this->requestCount);
    }

    public function testFetchesAgainWhenTheCachedEntryIsNotAUsableKeySet(): void
    {
        // An entry that no longer parses must not keep failing sign-ins until it expires.
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $key = array_key_first($this->cachedValues());
        self::assertIsString($key);
        $this->cache->set($key, '<html>Service Unavailable</html>');
        $this->respond(200, $this->jwksJson(self::KID));

        $set = $this->uriSet($this->cache);

        self::assertSame(2, $this->requestCount);
        self::assertSame($set->contents(), $this->cache->get($key));
    }

    public function testFetchesAgainWhenTheCachedEntryIsNotAString(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $key = array_key_first($this->cachedValues());
        self::assertIsString($key);
        $this->cache->set($key, ['keys' => []]);
        $this->respond(200, $this->jwksJson(self::KID));

        $this->uriSet($this->cache);

        self::assertSame(2, $this->requestCount);
    }

    public function testFetchesWhenTheCacheCannotBeRead(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('get')->willThrowException(new \RuntimeException('cache backend down'));
        $cache->method('set')->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('JWKS cache read failed; fetching instead', $this->anything());
        $this->respond(200, $this->jwksJson(self::KID));

        $set = new JsonWebKeySet($this->httpClient(), self::JWKS_URI, null, $logger, $cache);

        self::assertSame(self::$keyPair->publicKeyPem, $set->getSigningKeyAsPem(self::KID, 'RS384')->contents());
    }

    public function testLoadsTheSetWhenTheCacheCannotBeWritten(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('get')->willReturn(null);
        $cache->method('set')->willThrowException(new CacheException('cache backend down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('JWKS cache write failed', $this->anything());
        $this->respond(200, $this->jwksJson(self::KID));

        $set = new JsonWebKeySet($this->httpClient(), self::JWKS_URI, null, $logger, $cache);

        self::assertSame(self::$keyPair->publicKeyPem, $set->getSigningKeyAsPem(self::KID, 'RS384')->contents());
    }

    public function testInlineContentNeverTouchesTheCacheOrTheNetwork(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects($this->never())->method($this->anything());

        $set = new JsonWebKeySet($this->httpClient(), null, $this->jwksJson(self::KID), new NullLogger(), $cache);
        $set->refresh();

        self::assertSame(0, $this->requestCount);
        $this->expectException(JWKValidatorException::class);
        $set->getSigningKeyAsPem(self::ROTATED_KID, 'RS384');
    }

    public function testCacheKeysFitPsr16sPortableLength(): void
    {
        $this->respond(200, $this->jwksJson(self::KID), $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $set = $this->uriSet($this->cache);
        $this->captureRejection(fn (): object => $set->getSigningKeyAsPem('unknown-kid', 'RS384'));

        // One key for the set and one for the refresh cooldown.
        $keys = array_keys($this->cachedValues());
        self::assertCount(2, $keys);
        foreach ($keys as $key) {
            self::assertIsString($key);
            self::assertLessThanOrEqual(64, strlen($key));
        }
    }

    public function testUnknownKidRefetchesACachedSetAndFindsTheRotatedKey(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $this->respond(200, $this->jwksJson(self::KID, self::ROTATED_KID));
        $set = $this->uriSet($this->cache);

        $pem = $set->getSigningKeyAsPem(self::ROTATED_KID, 'RS384');

        self::assertSame(self::$rotatedKeyPair->publicKeyPem, $pem->contents());
        self::assertSame(2, $this->requestCount);
        // The refetched set replaces the cached one, so the next instance has the new key without a fetch.
        $next = $this->uriSet($this->cache);
        $nextPem = $next->getSigningKeyAsPem(self::ROTATED_KID, 'RS384');
        self::assertSame(self::$rotatedKeyPair->publicKeyPem, $nextPem->contents());
        self::assertSame(2, $this->requestCount);
    }

    public function testUnknownKidFailsAfterOneRefetch(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $this->respond(200, $this->jwksJson(self::KID));
        $set = $this->uriSet($this->cache);

        $exception = $this->captureRejection(fn (): object => $set->getSigningKeyAsPem('unknown-kid', 'RS384'));

        self::assertSame('No signing key found for the requested kid', $exception->getMessage());
        self::assertSame(2, $this->requestCount);
    }

    public function testUnknownKidDoesNotRefetchASetThisInstanceFetched(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $set = $this->uriSet($this->cache);

        $this->captureRejection(fn (): object => $set->getSigningKeyAsPem('unknown-kid', 'RS384'));

        self::assertSame(1, $this->requestCount);
    }

    public function testUnknownKidsRefetchAtMostOncePerCooldown(): void
    {
        // The kid comes from an unverified token header, so a stream of unknown
        // kids must not turn into a stream of fetches.
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $this->respond(200, $this->jwksJson(self::KID));

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $set = $this->uriSet($this->cache);
            $this->captureRejection(fn (): object => $set->getSigningKeyAsPem('attacker-kid-' . $attempt, 'RS384'));
        }

        self::assertSame(2, $this->requestCount, 'One fetch to fill the cache and one refetch');
    }

    public function testAKidlessLookupNeverRefetches(): void
    {
        $this->respond(200, $this->jwksJson(self::KID, self::ROTATED_KID));
        $this->uriSet($this->cache);
        $set = $this->uriSet($this->cache);

        $this->captureRejection(fn (): object => $set->getSoleSigningKeyAsPem('RS384'));

        self::assertSame(1, $this->requestCount);
    }

    public function testFailedRefetchKeepsTheCurrentAndCachedSets(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $cachedBefore = $this->cachedValues();
        $set = $this->uriSet($this->cache);
        $this->respond(500, 'upstream error');

        $exception = $this->captureRejection(fn (): object => $set->getSigningKeyAsPem('unknown-kid', 'RS384'));

        self::assertSame('JWKS endpoint returned HTTP status 500', $exception->getMessage());
        self::assertSame(self::$keyPair->publicKeyPem, $set->getSigningKeyAsPem(self::KID, 'RS384')->contents());
        $cachedAfter = array_filter($this->cachedValues(), is_string(...));
        self::assertSame(array_filter($cachedBefore, is_string(...)), $cachedAfter);
    }

    public function testAKeyThatDoesNotConvertRefetchesACachedSet(): void
    {
        // Another key converts, so the first fetch caches the set; the repaired key
        // must show up before the entry expires.
        $this->respond(200, $this->jwksWithBrokenKid(), $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $set = $this->uriSet($this->cache);

        $pem = $set->getSigningKeyAsPem(self::KID, 'RS384');

        self::assertSame(self::$keyPair->publicKeyPem, $pem->contents());
        self::assertSame(2, $this->requestCount);
        $cached = array_values(array_filter($this->cachedValues(), is_string(...)));
        self::assertSame([$this->jwksJson(self::KID)], $cached);
    }

    public function testAKeyThatStillDoesNotConvertFailsWithItsOwnErrorWithoutAnotherRefetch(): void
    {
        $this->respond(200, $this->jwksWithBrokenKid(), $this->jwksWithBrokenKid());
        $this->uriSet($this->cache);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $set = $this->uriSet($this->cache);
            $exception = $this->captureRejection(fn (): object => $set->getSigningKeyAsPem(self::KID, 'RS384'));
            self::assertSame('RSA JWK missing "n" or "e" parameter', $exception->getMessage());
        }

        self::assertSame(2, $this->requestCount, 'One fetch to fill the cache and one refetch');
    }

    public function testRefetchWithNoConvertibleKeyKeepsTheCurrentAndCachedSets(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $cachedBefore = array_filter($this->cachedValues(), is_string(...));
        $set = $this->uriSet($this->cache);
        $this->respond(200, '{"keys":[{"kty":"RSA","kid":"unknown-kid"}]}');

        $exception = $this->captureRejection(fn (): object => $set->getSigningKeyAsPem('unknown-kid', 'RS384'));

        self::assertSame('Refetched JWKS holds no key that converts to a public key', $exception->getMessage());
        self::assertSame(self::$keyPair->publicKeyPem, $set->getSigningKeyAsPem(self::KID, 'RS384')->contents());
        self::assertSame($cachedBefore, array_filter($this->cachedValues(), is_string(...)));
    }

    public function testNoRefetchWhenTheCooldownCannotBeRead(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $cache = $this->delegatingCache();
        $cache->method('has')->willThrowException(new CacheException('cache backend down'));
        $cache->method('set')->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('JWKS refresh cooldown unavailable; not refetching', $this->anything());
        $set = new JsonWebKeySet($this->httpClient(), self::JWKS_URI, null, $logger, $cache, refreshClaims: new CacheClaimStore($cache));

        $this->captureRejection(fn (): object => $set->getSigningKeyAsPem('unknown-kid', 'RS384'));

        self::assertSame(1, $this->requestCount);
    }

    public function testNoRefetchWhenTheCooldownCannotBeRecorded(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $cache = $this->delegatingCache();
        $cache->method('has')->willReturn(false);
        $cache->method('set')->willReturn(false);
        $set = new JsonWebKeySet($this->httpClient(), self::JWKS_URI, null, new NullLogger(), $cache, refreshClaims: new CacheClaimStore($cache));

        $this->captureRejection(fn (): object => $set->getSigningKeyAsPem('unknown-kid', 'RS384'));

        self::assertSame(1, $this->requestCount);
    }

    public function testAnUnknownKidNeverRefetchesWithoutAClaimStore(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $set = new JsonWebKeySet($this->httpClient(), self::JWKS_URI, null, new NullLogger(), $this->cache);

        $this->captureRejection(fn (): object => $set->getSigningKeyAsPem('unknown-kid', 'RS384'));

        self::assertSame(1, $this->requestCount);
    }

    public function testWorkersThatArriveTogetherRefetchOnce(): void
    {
        // A cache that never reports the cooldown is what two workers see when both check it
        // before either records it. The claim store, not the cache, must pick one of them.
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $this->respond(200, $this->jwksJson(self::KID));
        $cache = $this->delegatingCache();
        $cache->method('has')->willReturn(false);
        $cache->method('set')->willReturn(true);
        $claims = $this->atomicClaimStore();
        $first = $this->claimingSet($cache, $claims);
        $second = $this->claimingSet($cache, $claims);

        $this->captureRejection(fn (): object => $first->getSigningKeyAsPem('attacker-kid-1', 'RS384'));
        $this->captureRejection(fn (): object => $second->getSigningKeyAsPem('attacker-kid-2', 'RS384'));

        self::assertSame(2, $this->requestCount, 'One fetch to fill the cache and one refetch');
    }

    public function testClaimsTheRefetchPerJwksUriForTheCooldown(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $claims = $this->createMock(ClaimStoreInterface::class);
        $claims->expects($this->once())->method('claim')
            ->with($this->callback(static fn (string $key): bool => strlen($key) === 64), JsonWebKeySet::REFRESH_COOLDOWN_SECONDS)
            ->willReturn(false);
        $set = $this->claimingSet($this->cache, $claims);

        $this->captureRejection(fn (): object => $set->getSigningKeyAsPem('unknown-kid', 'RS384'));

        self::assertSame(1, $this->requestCount);
    }

    public function testNoRefetchWhenTheClaimStoreFails(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $claims = $this->createStub(ClaimStoreInterface::class);
        $claims->method('claim')->willThrowException(new \RuntimeException('APCu segment full'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('JWKS refresh cooldown unavailable; not refetching', $this->anything());
        $set = new JsonWebKeySet($this->httpClient(), self::JWKS_URI, null, $logger, $this->cache, refreshClaims: $claims);

        $this->captureRejection(fn (): object => $set->getSigningKeyAsPem('unknown-kid', 'RS384'));

        self::assertSame(1, $this->requestCount);
    }

    /**
     * @return array<string, array{array<string, string>, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function cacheLifetimeProvider(): array
    {
        $date = 'Tue, 01 Dec 2026 12:00:00 GMT';
        return [
            'no caching headers' => [[], JsonWebKeySet::DEFAULT_CACHE_TTL_SECONDS],
            'shorter max-age' => [['Cache-Control' => 'public, max-age=60'], 60],
            'longer max-age is capped' => [['Cache-Control' => 'max-age=86400'], JsonWebKeySet::DEFAULT_CACHE_TTL_SECONDS],
            'quoted max-age' => [['Cache-Control' => 'max-age="120"'], 120],
            'max-age wins over Expires' => [
                ['Cache-Control' => 'max-age=30', 'Date' => $date, 'Expires' => 'Tue, 01 Dec 2026 12:02:00 GMT'],
                30,
            ],
            'Expires less Date' => [['Date' => $date, 'Expires' => 'Tue, 01 Dec 2026 12:01:30 GMT'], 90],
            'Expires without Date' => [['Expires' => 'Tue, 01 Dec 2026 12:01:30 GMT'], JsonWebKeySet::DEFAULT_CACHE_TTL_SECONDS],
            'unparseable Date' => [['Date' => 'yesterday-ish', 'Expires' => 'Tue, 01 Dec 2026 12:01:30 GMT'], JsonWebKeySet::DEFAULT_CACHE_TTL_SECONDS],
            'no-store' => [['Cache-Control' => 'no-store'], 0],
            'no-cache' => [['Cache-Control' => 'No-Cache'], 0],
            'max-age of zero' => [['Cache-Control' => 'max-age=0'], 0],
            'malformed max-age' => [['Cache-Control' => 'max-age=soon'], 0],
            'max-age without an argument' => [['Cache-Control' => 'max-age'], 0],
            'max-age with an empty argument' => [['Cache-Control' => 'max-age='], 0],
            'max-age with an unmatched quote' => [['Cache-Control' => 'max-age="60'], 0],
            'max-age with a trailing quote only' => [['Cache-Control' => 'max-age=60"'], 0],
            'max-age with spaces around the equals sign' => [['Cache-Control' => 'max-age = 60'], 0],
            'directive that only starts with max-age' => [['Cache-Control' => 'max-agent=5'], JsonWebKeySet::DEFAULT_CACHE_TTL_SECONDS],
            'Expires in the past' => [['Date' => $date, 'Expires' => 'Tue, 01 Dec 2026 11:00:00 GMT'], 0],
            'unparseable Expires' => [['Date' => $date, 'Expires' => 'never-ish'], 0],
            'repeated max-age' => [['Cache-Control' => 'max-age=60, max-age=120'], 0],
            'malformed max-age before a valid one' => [['Cache-Control' => 'max-age=soon, max-age=120'], 0],
            'zero max-age before a valid one' => [['Cache-Control' => 'max-age=0, max-age=120'], 0],
            'Age counts against max-age' => [['Cache-Control' => 'max-age=60', 'Age' => '20'], 40],
            'Age past max-age' => [['Cache-Control' => 'max-age=60', 'Age' => '90'], 0],
            'Age counts against Expires' => [
                ['Date' => $date, 'Expires' => 'Tue, 01 Dec 2026 12:01:30 GMT', 'Age' => '30'],
                60,
            ],
            'Age without freshness information' => [['Age' => '1000'], JsonWebKeySet::DEFAULT_CACHE_TTL_SECONDS],
            'malformed Age is ignored' => [['Cache-Control' => 'max-age=60', 'Age' => 'old'], 60],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('cacheLifetimeProvider')]
    public function testCachesForTheLifetimeTheResponseAllows(array $headers, int $ttl): void
    {
        $body = $this->jwksJson(self::KID);
        $this->responses[] = new Response(200, $headers, $body);
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturn(null);
        if ($ttl > 0) {
            $cache->expects($this->once())->method('set')->with($this->isString(), $body, $ttl)->willReturn(true);
            $cache->expects($this->never())->method('delete');
        } else {
            // A response that may not be cached also drops any older copy.
            $cache->expects($this->never())->method('set');
            $cache->expects($this->once())->method('delete')->willReturn(true);
        }

        $this->uriSet($cache);
    }

    public function testRefetchThatMayNotBeCachedDropsTheCachedSet(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $this->uriSet($this->cache);
        $this->responses[] = new Response(200, ['Cache-Control' => 'no-store'], $this->jwksJson(self::KID, self::ROTATED_KID));

        $pem = $this->uriSet($this->cache)->getSigningKeyAsPem(self::ROTATED_KID, 'RS384');

        self::assertSame(self::$rotatedKeyPair->publicKeyPem, $pem->contents());
        self::assertNotContains($this->jwksJson(self::KID), $this->cachedValues());
    }

    /**
     * @return array<string, array{int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function nonPositiveTtlProvider(): array
    {
        return ['zero' => [0], 'negative' => [-5]];
    }

    #[DataProvider('nonPositiveTtlProvider')]
    public function testRejectsANonPositiveTtl(int $ttl): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('JWKS cache TTL must be at least one second');

        new JsonWebKeySet($this->httpClient(), self::JWKS_URI, null, new NullLogger(), $this->cache, $ttl);
    }

    public function testForgettingTheCachedSetMakesTheNextLookupFetch(): void
    {
        $this->respond(200, $this->jwksJson(self::KID), $this->jwksJson(self::KID));
        $this->uriSet($this->cache);

        JsonWebKeySet::forgetCachedSet($this->cache, self::JWKS_URI);
        $this->uriSet($this->cache);

        self::assertSame(2, $this->requestCount);
    }

    public function testForgettingReportsACacheThatThrows(): void
    {
        $failure = new CacheException('cache offline');
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('delete')->willThrowException($failure);

        $exception = $this->captureRejection(static function () use ($cache): void {
            JsonWebKeySet::forgetCachedSet($cache, self::JWKS_URI);
        });

        self::assertSame($failure, $exception->getPrevious());
    }

    public function testForgettingReportsACacheThatRefusesTheDelete(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('delete')->willReturn(false);

        $this->expectException(JWKValidatorException::class);
        $this->expectExceptionMessage('Failed to clear the cached JWKS');

        JsonWebKeySet::forgetCachedSet($cache, self::JWKS_URI);
    }

    public function testAStoreTheCacheRefusesIsLogged(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('get')->willReturn(null);
        $cache->method('set')->willReturn(false);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('JWKS cache write failed', $this->anything());

        new JsonWebKeySet($this->httpClient(), self::JWKS_URI, null, $logger, $cache);
    }

    public function testTheClientFactoryRunsOnlyWhenTheSetMustBeFetched(): void
    {
        $this->respond(200, $this->jwksJson(self::KID));
        $calls = 0;
        $factory = function () use (&$calls): ClientInterface {
            $calls++;
            return $this->httpClient();
        };

        new JsonWebKeySet($factory, self::JWKS_URI, null, new NullLogger(), $this->cache);
        $cached = new JsonWebKeySet($factory, self::JWKS_URI, null, new NullLogger(), $this->cache);

        self::assertSame(1, $calls);
        self::assertSame(self::$keyPair->publicKeyPem, $cached->getSigningKeyAsPem(self::KID, 'RS384')->contents());
    }

    public function testAClientFactoryFailureReachesTheCallerUnwrapped(): void
    {
        $refusal = new \DomainException('jwks_uri refused');

        // A wrapped refusal would arrive as a JWKValidatorException and fail this expectation.
        $this->expectExceptionObject($refusal);

        new JsonWebKeySet(static fn (): ClientInterface => throw $refusal, self::JWKS_URI, null, new NullLogger());
    }

    /**
     * A cache stub whose reads come from $this->cache; the test configures has() and set().
     *
     * @return CacheInterface&\PHPUnit\Framework\MockObject\Stub
     */
    private function delegatingCache(): CacheInterface
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('get')->willReturnCallback(fn (string $key): mixed => $this->cache->get($key));
        return $cache;
    }

    /**
     * @param callable(): mixed $action
     */
    private function captureRejection(callable $action): JWKValidatorException
    {
        try {
            $action();
        } catch (JWKValidatorException $exception) {
            return $exception;
        }
        // @codeCoverageIgnoreStart
        // Reached only when the code under test fails to reject, which a passing run never does.
        self::fail('Expected a JWKValidatorException');
        // @codeCoverageIgnoreEnd
    }

    /**
     * The stored entries; ArrayAdapter also records each miss as a null entry, which this leaves out.
     *
     * @return array<mixed>
     */
    private function cachedValues(): array
    {
        return array_filter($this->pool->getValues(), static fn (mixed $value): bool => $value !== null);
    }

    private function respond(int $status, string ...$bodies): void
    {
        foreach ($bodies as $body) {
            $this->responses[] = new Response($status, [], $body);
        }
    }

    private function httpClient(): ClientInterface
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback(function (): ResponseInterface {
            $this->requestCount++;
            $response = array_shift($this->responses);
            self::assertInstanceOf(ResponseInterface::class, $response, 'Unexpected JWKS request');
            return $response;
        });
        return $client;
    }

    private function claimingSet(CacheInterface $cache, ClaimStoreInterface $claims): JsonWebKeySet
    {
        return new JsonWebKeySet($this->httpClient(), self::JWKS_URI, null, new NullLogger(), $cache, refreshClaims: $claims);
    }

    /**
     * Stands in for ApcuClaimStore, which needs APCu enabled for the CLI.
     */
    private function atomicClaimStore(): ClaimStoreInterface
    {
        return new class implements ClaimStoreInterface {
            /** @var array<string, true> */
            private array $claimed = [];

            public function claim(string $key, int $ttlSeconds): bool
            {
                if (isset($this->claimed[$key])) {
                    return false;
                }
                $this->claimed[$key] = true;
                return true;
            }
        };
    }

    private function uriSet(?CacheInterface $cache): JsonWebKeySet
    {
        $claims = $cache instanceof CacheInterface ? new CacheClaimStore($cache) : null;
        return new JsonWebKeySet($this->httpClient(), self::JWKS_URI, null, new NullLogger(), $cache, refreshClaims: $claims);
    }

    /**
     * A set whose KID entry has no key material, beside a rotated key that converts.
     */
    private function jwksWithBrokenKid(): string
    {
        return Json::encode(['keys' => [
            ['kty' => 'RSA', 'kid' => self::KID],
            [
                'kty' => 'RSA',
                'kid' => self::ROTATED_KID,
                'n' => self::$rotatedKeyPair->modulus,
                'e' => self::$rotatedKeyPair->exponent,
            ],
        ]]);
    }

    private function jwksJson(string ...$kids): string
    {
        $keys = [];
        foreach ($kids as $kid) {
            $pair = $kid === self::ROTATED_KID ? self::$rotatedKeyPair : self::$keyPair;
            $keys[] = ['kty' => 'RSA', 'kid' => $kid, 'n' => $pair->modulus, 'e' => $pair->exponent];
        }
        return Json::encode(['keys' => $keys]);
    }
}
