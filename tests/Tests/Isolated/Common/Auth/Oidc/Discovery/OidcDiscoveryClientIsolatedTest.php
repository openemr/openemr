<?php

/**
 * Isolated tests for OidcDiscoveryClient: fetching, caching, the issuer match,
 * the jwks_uri host rule, and the document size cap.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc\Discovery;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcDiscoveryClient;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcDiscoveryException;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Tests\Isolated\Common\Http\RequestRecorder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

final class OidcDiscoveryClientIsolatedTest extends TestCase
{
    private const ISSUER = 'https://accounts.example.com';

    private MockHandler $responses;

    private RequestRecorder $recorder;
    private Client $httpClient;
    private Psr16Cache $cache;

    protected function setUp(): void
    {
        $this->responses = new MockHandler();
        $this->recorder = new RequestRecorder();
        $stack = HandlerStack::create($this->responses);
        $stack->push($this->recorder);
        $this->httpClient = new Client(['handler' => $stack]);
        $this->cache = new Psr16Cache(new ArrayAdapter());
    }

    /**
     * @param list<string> $crossHostJwksHosts
     */
    private function client(array $crossHostJwksHosts = []): OidcDiscoveryClient
    {
        return new OidcDiscoveryClient($this->httpClient, $this->cache, $crossHostJwksHosts);
    }

    private function queueDocument(string $issuer = self::ISSUER, ?string $jwksUri = null): void
    {
        $this->responses->append(new Response(200, [], Json::encode([
            'issuer' => $issuer,
            'jwks_uri' => $jwksUri ?? $issuer . '/jwks',
            'response_types_supported' => ['code'],
        ])));
    }

    private function metadataFailure(): OidcDiscoveryException
    {
        $failure = null;
        try {
            $this->client()->getMetadata(self::ISSUER);
        } catch (OidcDiscoveryException $e) {
            $failure = $e;
        }
        $this->assertInstanceOf(OidcDiscoveryException::class, $failure);
        return $failure;
    }

    private function requestedUrl(int $index): string
    {
        return (string) $this->recorder->sent[$index]['request']->getUri();
    }

    public function testGetMetadataFetchesTheWellKnownDocument(): void
    {
        $this->queueDocument();

        $metadata = $this->client()->getMetadata(self::ISSUER . '/');

        $this->assertSame(self::ISSUER, $metadata->issuer);
        $this->assertSame(self::ISSUER . '/jwks', $metadata->jwksUri);
        $this->assertCount(1, $this->recorder->sent);
        $this->assertSame(self::ISSUER . '/.well-known/openid-configuration', $this->requestedUrl(0));
    }

    public function testGetMetadataUsesTheCache(): void
    {
        $this->queueDocument();
        $client = $this->client();

        $client->getMetadata(self::ISSUER);
        $metadata = $client->getMetadata(self::ISSUER);

        $this->assertSame(self::ISSUER . '/jwks', $metadata->jwksUri);
        $this->assertCount(1, $this->recorder->sent);
    }

    public function testRefreshMetadataFetchesAgainAndUpdatesTheCache(): void
    {
        $this->queueDocument();
        $this->queueDocument(jwksUri: self::ISSUER . '/rotated');
        $client = $this->client();

        $client->getMetadata(self::ISSUER);
        $refreshed = $client->refreshMetadata(self::ISSUER);
        $cached = $client->getMetadata(self::ISSUER);

        $this->assertSame(self::ISSUER . '/rotated', $refreshed->jwksUri);
        $this->assertSame(self::ISSUER . '/rotated', $cached->jwksUri);
        $this->assertCount(2, $this->recorder->sent);
    }

    public function testCachedDocumentIsCheckedAgainstTheCurrentHostList(): void
    {
        $this->queueDocument(jwksUri: 'https://keys.example.net/jwks');
        $this->client(['keys.example.net'])->getMetadata(self::ISSUER);

        $this->expectException(OidcDiscoveryException::class);
        $this->expectExceptionMessage('jwks_uri is on neither the issuer host nor an allowed host');
        $this->client()->getMetadata(self::ISSUER);
    }

    public function testCacheEntryThatIsNotADocumentIsRefetched(): void
    {
        $this->cache->set('oidc_discovery_' . hash('sha256', self::ISSUER), ['not' => 'a string']);
        $this->queueDocument();

        $this->client()->getMetadata(self::ISSUER);

        $this->assertCount(1, $this->recorder->sent);
    }

    public function testCustomTtlIsPassedToTheCache(): void
    {
        $this->queueDocument();
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturn(null);
        $cache->expects($this->once())
            ->method('set')
            ->with('oidc_discovery_' . hash('sha256', self::ISSUER), $this->isString(), 300)
            ->willReturn(true);

        (new OidcDiscoveryClient($this->httpClient, $cache, [], 300))->getMetadata(self::ISSUER);
    }

    public function testTransportFailureIsWrapped(): void
    {
        $this->responses->append(new ConnectException('refused', new Request('GET', self::ISSUER)));

        $failure = $this->metadataFailure();

        $this->assertSame('Failed to fetch the OIDC discovery document', $failure->getMessage());
        $this->assertInstanceOf(ConnectException::class, $failure->getPrevious());
    }

    public function testMalformedIssuerUrlIsRejectedBeforeAnyRequest(): void
    {
        $this->expectException(OidcDiscoveryException::class);
        $this->expectExceptionMessage('OIDC URL is malformed');

        try {
            $this->client()->getMetadata('https://:80');
        } finally {
            $this->assertCount(0, $this->recorder->sent);
        }
    }

    public function testHttpIssuerIsRejectedBeforeAnyRequest(): void
    {
        $this->expectException(OidcDiscoveryException::class);
        $this->expectExceptionMessage('OIDC URL must use https');

        try {
            $this->client()->getMetadata('http://accounts.example.com');
        } finally {
            $this->assertCount(0, $this->recorder->sent);
        }
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function issuerWithExtraPartsProvider(): array
    {
        return [
            'query' => ['https://accounts.example.com?tenant=a'],
            'fragment' => ['https://accounts.example.com#x'],
            'userinfo' => ['https://user@accounts.example.com'],
            'empty query' => ['https://accounts.example.com?'],
            'empty fragment' => ['https://accounts.example.com/tenant#'],
            'empty userinfo' => ['https://@accounts.example.com'],
        ];
    }

    #[DataProvider('issuerWithExtraPartsProvider')]
    public function testIssuerWithAQueryFragmentOrUserinfoIsRejectedBeforeAnyRequest(string $issuer): void
    {
        $client = $this->client();
        foreach ([$client->getMetadata(...), $client->refreshMetadata(...)] as $call) {
            $failure = null;
            try {
                $call($issuer);
            } catch (OidcDiscoveryException $e) {
                $failure = $e;
            }
            $this->assertInstanceOf(OidcDiscoveryException::class, $failure);
            $this->assertSame('OIDC issuer URL must not have a query, fragment or userinfo', $failure->getMessage());
        }
        $this->assertCount(0, $this->recorder->sent);
    }

    public function testIssuerWithAPathIsAccepted(): void
    {
        // An @ in the path is not userinfo.
        $issuer = self::ISSUER . '/realms/team@example';
        $this->queueDocument($issuer);

        $metadata = $this->client()->getMetadata($issuer);

        $this->assertSame($issuer, $metadata->issuer);
        $this->assertSame($issuer . '/.well-known/openid-configuration', $this->requestedUrl(0));
    }

    /**
     * @return array<string, array{int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function nonPositiveTtlProvider(): array
    {
        return ['zero' => [0], 'negative' => [-1]];
    }

    #[DataProvider('nonPositiveTtlProvider')]
    public function testNonPositiveTtlIsRejected(int $ttl): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('OIDC discovery cache TTL must be at least one second');

        new OidcDiscoveryClient($this->httpClient, $this->cache, [], $ttl);
    }

    public function testNon200ResponseIsRejected(): void
    {
        $this->responses->append(new Response(404));

        $this->expectException(OidcDiscoveryException::class);
        $this->expectExceptionMessage('OIDC discovery endpoint returned HTTP 404');
        $this->client()->getMetadata(self::ISSUER);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badBodyProvider(): array
    {
        return [
            'not JSON' => ['{not json', 'OIDC discovery document is not valid JSON'],
            'JSON string' => ['"https://accounts.example.com"', 'OIDC discovery document is not a JSON object'],
            'missing fields' => [
                '{"response_types_supported": ["code"]}',
                'Discovery document missing required fields: issuer, jwks_uri',
            ],
            'issuer mismatch' => [
                '{"issuer": "https://evil.example.com", "jwks_uri": "https://evil.example.com/jwks"}',
                'OIDC discovery document names a different issuer',
            ],
            'jwks_uri on another host' => [
                '{"issuer": "https://accounts.example.com", "jwks_uri": "https://evil.example.com/jwks"}',
                'jwks_uri is on neither the issuer host nor an allowed host',
            ],
            'relative jwks_uri' => [
                '{"issuer": "https://accounts.example.com", "jwks_uri": "/jwks"}',
                'OIDC URL must use https',
            ],
            'http jwks_uri' => [
                '{"issuer": "https://accounts.example.com", "jwks_uri": "http://accounts.example.com/jwks"}',
                'OIDC URL must use https',
            ],
            'jwks_uri without a host' => [
                '{"issuer": "https://accounts.example.com", "jwks_uri": "https:/jwks"}',
                'OIDC URL has no host',
            ],
            'malformed jwks_uri' => [
                '{"issuer": "https://accounts.example.com", "jwks_uri": "https://"}',
                'OIDC URL is malformed',
            ],
        ];
    }

    #[DataProvider('badBodyProvider')]
    public function testUntrustworthyDocumentIsRejectedAndNotCached(string $body, string $message): void
    {
        $this->responses->append(new Response(200, [], $body));

        $this->assertSame($message, $this->metadataFailure()->getMessage());
        $this->assertFalse($this->cache->has('oidc_discovery_' . hash('sha256', self::ISSUER)));
    }

    public function testIssuerMatchIgnoresATrailingSlash(): void
    {
        $this->queueDocument(self::ISSUER . '/', self::ISSUER . '/jwks');

        $metadata = $this->client()->getMetadata(self::ISSUER);

        $this->assertSame(self::ISSUER . '/', $metadata->issuer);
    }

    public function testJwksUriOnAnAllowedHostIsAccepted(): void
    {
        $this->queueDocument(jwksUri: 'https://WWW.GoogleApis.com/service_accounts/v1/jwk/securetoken');

        $metadata = $this->client(['www.googleapis.com'])->getMetadata(self::ISSUER);

        $this->assertSame('https://WWW.GoogleApis.com/service_accounts/v1/jwk/securetoken', $metadata->jwksUri);
    }

    public function testJwksUriHostMatchIsCaseInsensitive(): void
    {
        $this->queueDocument(jwksUri: 'https://Accounts.Example.com/jwks');

        $metadata = $this->client()->getMetadata(self::ISSUER);

        $this->assertSame('https://Accounts.Example.com/jwks', $metadata->jwksUri);
    }

    public function testDocumentAtTheSizeCapIsAccepted(): void
    {
        $document = Json::encode(['issuer' => self::ISSUER, 'jwks_uri' => self::ISSUER . '/jwks']);
        $padded = $document . str_repeat(' ', OidcDiscoveryClient::MAX_DOCUMENT_BYTES - strlen($document));
        $this->responses->append(new Response(200, [], $padded));

        $metadata = $this->client()->getMetadata(self::ISSUER);

        $this->assertSame(self::ISSUER, $metadata->issuer);
    }

    public function testDocumentOverTheSizeCapIsRejected(): void
    {
        $document = Json::encode(['issuer' => self::ISSUER, 'jwks_uri' => self::ISSUER . '/jwks']);
        $padded = $document . str_repeat(' ', OidcDiscoveryClient::MAX_DOCUMENT_BYTES + 1 - strlen($document));
        $this->responses->append(new Response(200, [], $padded));

        $this->expectException(OidcDiscoveryException::class);
        $this->expectExceptionMessage('OIDC discovery document is larger than 65536 bytes');
        $this->client()->getMetadata(self::ISSUER);
    }

    public function testBodyReadFailureIsWrapped(): void
    {
        $body = $this->createStub(StreamInterface::class);
        $body->method('eof')->willReturn(false);
        $body->method('read')->willThrowException(new \RuntimeException('stream detached'));
        $this->responses->append(new Response(200, [], $body));

        $this->expectException(OidcDiscoveryException::class);
        $this->expectExceptionMessage('Failed to read the OIDC discovery document');
        $this->client()->getMetadata(self::ISSUER);
    }

    public function testBodyThatStopsYieldingBytesEndsTheRead(): void
    {
        $body = $this->createStub(StreamInterface::class);
        $body->method('eof')->willReturn(false);
        $body->method('read')->willReturn('');
        $this->responses->append(new Response(200, [], $body));

        $this->expectException(OidcDiscoveryException::class);
        $this->expectExceptionMessage('OIDC discovery document is not valid JSON');
        $this->client()->getMetadata(self::ISSUER);
    }
}
