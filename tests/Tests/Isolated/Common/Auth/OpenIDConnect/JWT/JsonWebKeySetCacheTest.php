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

use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeySet;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JWKValidatorException;
use OpenEMR\Tests\Isolated\Common\Auth\Oidc\Discovery\FakeHttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Filesystem\Filesystem;

final class JsonWebKeySetCacheTest extends TestCase
{
    private const JWKS_URI = 'https://accounts.example.com/jwks';
    private const JWKS_JSON = '{"keys":[{"kty":"RSA","kid":"k1","alg":"RS256","n":"x","e":"AQAB"}]}';

    private FakeHttpClient $httpClient;
    private string $cacheDir;
    private Psr16Cache $cache;

    protected function setUp(): void
    {
        $this->httpClient = new FakeHttpClient();
        $this->cacheDir = sys_get_temp_dir() . '/jwks_cache_test_' . bin2hex(random_bytes(8));
        (new Filesystem())->mkdir($this->cacheDir, 0o755);
        $this->cache = new Psr16Cache(new FilesystemAdapter('', 0, $this->cacheDir));
    }

    protected function tearDown(): void
    {
        $this->cache->clear();
        (new Filesystem())->remove($this->cacheDir);
    }

    public function testFetchesFromHttpWhenNoCacheProvided(): void
    {
        $this->httpClient->setNextResponse(200, self::JWKS_JSON);

        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger());

        self::assertSame(self::JWKS_JSON, $set->contents());
        self::assertSame(1, $this->httpClient->getRequestCount());
    }

    public function testCacheMissPopulatesCacheAndFetchesOverHttp(): void
    {
        $this->httpClient->setNextResponse(200, self::JWKS_JSON);

        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $this->cache);

        self::assertSame(self::JWKS_JSON, $set->contents());
        self::assertSame(1, $this->httpClient->getRequestCount());

        // A fresh instance with the same URI + same cache must hit cache, not HTTP.
        $secondSet = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $this->cache);

        self::assertSame(self::JWKS_JSON, $secondSet->contents());
        self::assertSame(1, $this->httpClient->getRequestCount(), 'Second construction should be served from cache');
    }

    public function testErrorStatusIsRejectedAndNotCached(): void
    {
        // The body parses as JWKS on purpose: the status alone must reject it.
        $this->httpClient->setNextResponse(503, self::JWKS_JSON);

        try {
            new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $this->cache);
            self::fail('Expected JWKValidatorException for an error status');
        } catch (JWKValidatorException $exception) {
            self::assertSame('JWKS endpoint returned HTTP status 503', $exception->getMessage());
        }
        self::assertFalse($this->cache->has($this->cacheKey()));

        $this->httpClient->setNextResponse(200, self::JWKS_JSON);
        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $this->cache);

        self::assertSame(self::JWKS_JSON, $set->contents());
        self::assertSame(2, $this->httpClient->getRequestCount());
    }

    public function testUnparsableBodyIsNotCached(): void
    {
        $this->httpClient->setNextResponse(200, '<html>Service Unavailable</html>');

        try {
            new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $this->cache);
            self::fail('Expected JWKValidatorException for an unparsable body');
        } catch (JWKValidatorException $exception) {
            self::assertSame('Malformed JWKS: invalid JSON', $exception->getMessage());
        }

        self::assertFalse($this->cache->has($this->cacheKey()));
    }

    public function testUnusableCachedEntryIsFetchedAgainAndReplaced(): void
    {
        // An error page cached before entries were validated must not keep failing logins.
        $this->cache->set($this->cacheKey(), '<html>Service Unavailable</html>');
        $this->httpClient->setNextResponse(200, self::JWKS_JSON);

        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $this->cache);

        self::assertSame(self::JWKS_JSON, $set->contents());
        self::assertSame(1, $this->httpClient->getRequestCount());
        self::assertSame(self::JWKS_JSON, $this->cache->get($this->cacheKey()));
    }

    public function testFailedRefreshKeepsTheCachedSet(): void
    {
        $this->httpClient->setNextResponse(200, self::JWKS_JSON);
        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $this->cache);

        $this->httpClient->setNextResponse(500, 'upstream error');
        try {
            $set->refresh();
            self::fail('Expected JWKValidatorException for an error status');
        } catch (JWKValidatorException) {
            self::assertSame(self::JWKS_JSON, $this->cache->get($this->cacheKey()));
        }
    }

    public function testRefreshWithNoUsableKeyKeepsTheCachedSet(): void
    {
        $this->httpClient->setNextResponse(200, self::JWKS_JSON);
        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $this->cache);

        $this->httpClient->setNextResponse(200, '{"keys":[{}]}');
        try {
            $set->refresh();
            self::fail('Expected JWKValidatorException for a key set with no usable key');
        } catch (JWKValidatorException $exception) {
            self::assertSame('Malformed JWKS: no key usable for signature verification', $exception->getMessage());
            self::assertSame(self::JWKS_JSON, $this->cache->get($this->cacheKey()));
            self::assertSame(self::JWKS_JSON, $set->contents());
        }
    }

    private function cacheKey(): string
    {
        return 'oidc_jwks_' . hash('sha256', self::JWKS_URI);
    }

    public function testInlineJwksDoesNotTouchHttpOrCache(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        foreach (['get', 'set', 'has', 'delete', 'getMultiple', 'setMultiple', 'deleteMultiple', 'clear'] as $method) {
            $cache->expects($this->never())->method($method);
        }

        $set = new JsonWebKeySet($this->httpClient, null, self::JWKS_JSON, new NullLogger(), $cache);
        $set->refresh();

        self::assertSame(self::JWKS_JSON, $set->contents());
        self::assertSame(0, $this->httpClient->getRequestCount());
    }

    public function testCacheReadFailureFallsBackToHttp(): void
    {
        $brokenCache = new class implements CacheInterface {
            public function get(string $key, mixed $default = null): mixed
            {
                throw new \RuntimeException('cache read exploded');
            }

            public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
            {
                return true;
            }

            public function delete(string $key): bool
            {
                return true;
            }

            public function clear(): bool
            {
                return true;
            }

            /**
             * @return iterable<string, mixed>
             */
            public function getMultiple(iterable $keys, mixed $default = null): iterable
            {
                return [];
            }

            /** @param iterable<mixed> $values */
            public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
            {
                return true;
            }

            /** @param iterable<mixed> $keys */
            public function deleteMultiple(iterable $keys): bool
            {
                return true;
            }

            public function has(string $key): bool
            {
                return false;
            }
        };

        $this->httpClient->setNextResponse(200, self::JWKS_JSON);

        $set = new JsonWebKeySet($this->httpClient, self::JWKS_URI, null, new NullLogger(), $brokenCache);

        self::assertSame(self::JWKS_JSON, $set->contents());
        self::assertSame(1, $this->httpClient->getRequestCount());
    }
}
