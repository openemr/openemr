<?php

/**
 * Isolated tests for SsrfSafeHttpClient. DNS answers come from a validator
 * subclass, and a recording middleware in front of Guzzle's mock handler
 * captures each request's options, so no test touches the network.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use OpenEMR\Common\Http\SsrfBlockedException;
use OpenEMR\Common\Http\SsrfBlockReason;
use OpenEMR\Common\Http\SsrfSafeHttpClient;
use OpenEMR\Common\Http\SsrfSafeUrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SsrfSafeHttpClientIsolatedTest extends TestCase
{
    private const MAX_BYTES = 4096;

    private MockHandler $responses;

    private RequestRecorder $recorder;

    protected function setUp(): void
    {
        $this->responses = new MockHandler();
        $this->recorder = new RequestRecorder();
    }

    /**
     * @param list<string> $ipv4
     * @param list<string> $ipv6
     */
    private function client(
        array $ipv4 = [],
        array $ipv6 = [],
        ?SsrfSafeUrlValidator $validator = null,
    ): SsrfSafeHttpClient {
        $stack = HandlerStack::create($this->responses);
        $stack->push($this->recorder);

        return new SsrfSafeHttpClient(
            // The proxy default shows that each request overrides it.
            new Client(['handler' => $stack, RequestOptions::PROXY => 'http://proxy.internal:3128']),
            $validator ?? new FixedDnsUrlValidator(['https'], $ipv4, $ipv6),
            self::MAX_BYTES,
            connectTimeoutSeconds: 2.0,
            timeoutSeconds: 4.0,
        );
    }

    /**
     * @return array<mixed>
     */
    private function sentOptions(): array
    {
        $this->assertCount(1, $this->recorder->sent);
        return $this->recorder->sent[0]['options'];
    }

    private function sendExpectingBlock(SsrfSafeHttpClient $client, Request $request): SsrfBlockedException
    {
        $blocked = null;
        try {
            $client->sendRequest($request);
        } catch (SsrfBlockedException $e) {
            $blocked = $e;
        }
        $this->assertInstanceOf(SsrfBlockedException::class, $blocked);
        return $blocked;
    }

    /**
     * @return array<mixed>
     */
    private function sentCurlOptions(): array
    {
        $curl = $this->sentOptions()['curl'] ?? null;
        $this->assertIsArray($curl);
        return $curl;
    }

    public function testPinsTheConnectionToEveryValidatedAddress(): void
    {
        $this->responses->append(new Response(200, [], 'ok'));

        $response = $this->client(['93.184.215.14', '93.184.215.15'], ['2606:2800:21f:cb07:6820:80da:af6b:8b2c'])
            ->sendRequest(new Request('GET', 'https://idp.example.com/.well-known/openid-configuration'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            ['idp.example.com:443:93.184.215.14,93.184.215.15,[2606:2800:21f:cb07:6820:80da:af6b:8b2c]'],
            $this->sentCurlOptions()[CURLOPT_RESOLVE],
        );
    }

    public function testPinUsesAnExplicitPort(): void
    {
        $this->responses->append(new Response(200));

        $this->client(['93.184.215.14'])->sendRequest(new Request('GET', 'https://idp.example.com:8443/jwks'));

        $this->assertSame(['idp.example.com:8443:93.184.215.14'], $this->sentCurlOptions()[CURLOPT_RESOLVE]);
    }

    public function testBoundsTheRequestAndRefusesRedirects(): void
    {
        $this->responses->append(new Response(200));

        $this->client(['93.184.215.14'])->sendRequest(new Request('GET', 'https://idp.example.com/jwks'));

        $options = $this->sentOptions();
        $this->assertFalse($options[RequestOptions::ALLOW_REDIRECTS]);
        $this->assertFalse($options[RequestOptions::HTTP_ERRORS]);
        $this->assertSame('', $options[RequestOptions::PROXY]);
        $this->assertSame(2.0, $options[RequestOptions::CONNECT_TIMEOUT]);
        $this->assertSame(4.0, $options[RequestOptions::TIMEOUT]);
        $this->assertInstanceOf(DroppingStream::class, $options[RequestOptions::SINK]);
        $this->assertSame(self::MAX_BYTES, $this->sentCurlOptions()[CURLOPT_MAXFILESIZE_LARGE]);
    }

    public function testSinkRefusesBytesPastTheLimit(): void
    {
        $this->responses->append(new Response(200));
        $this->client(['93.184.215.14'])->sendRequest(new Request('GET', 'https://idp.example.com/jwks'));
        $sink = $this->sentOptions()[RequestOptions::SINK];
        $this->assertInstanceOf(DroppingStream::class, $sink);

        $this->assertSame(self::MAX_BYTES, $sink->write(str_repeat('a', self::MAX_BYTES + 10)));
        $this->assertSame(0, $sink->write('a'));
    }

    public function testReturnsErrorResponsesInsteadOfThrowing(): void
    {
        $this->responses->append(new Response(503));

        $response = $this->client(['93.184.215.14'])->sendRequest(new Request('GET', 'https://idp.example.com/jwks'));

        $this->assertSame(503, $response->getStatusCode());
    }

    public function testIpLiteralIsSentWithoutAPin(): void
    {
        $this->responses->append(new Response(200));

        $this->client()->sendRequest(new Request('GET', 'https://93.184.215.14/jwks'));

        $this->assertArrayNotHasKey(CURLOPT_RESOLVE, $this->sentCurlOptions());
    }

    public function testIpv6LiteralIsSentWithoutAPin(): void
    {
        $this->responses->append(new Response(200));

        $this->client()->sendRequest(new Request('GET', 'https://[2606:4700:4700::1111]/jwks'));

        $this->assertArrayNotHasKey(CURLOPT_RESOLVE, $this->sentCurlOptions());
    }

    public function testVerifiesCertificatesEvenWhenTheInnerClientDoesNot(): void
    {
        $this->responses->append(new Response(200));
        $stack = HandlerStack::create($this->responses);
        $stack->push($this->recorder);
        $client = new SsrfSafeHttpClient(
            new Client(['handler' => $stack, RequestOptions::VERIFY => false]),
            new FixedDnsUrlValidator(['https'], ['93.184.215.14'], []),
            self::MAX_BYTES,
        );

        $client->sendRequest(new Request('GET', 'https://idp.example.com/jwks'));

        $this->assertTrue($this->sentOptions()[RequestOptions::VERIFY]);
    }

    public function testLiteralIsSentWithAValidatorThatDoesNotResolve(): void
    {
        $this->responses->append(new Response(200));

        $this->client(validator: new SsrfSafeUrlValidator(['https'], resolveDns: false))
            ->sendRequest(new Request('GET', 'https://93.184.215.14/jwks'));

        $this->assertArrayNotHasKey(CURLOPT_RESOLVE, $this->sentCurlOptions());
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unpinnedHostProvider(): array
    {
        return [
            'hostname' => ['https://idp.example.com/jwks'],
            'short-form loopback' => ['https://127.1/jwks'],
            'hex loopback' => ['https://0x7f000001/jwks'],
            'decimal loopback' => ['https://2130706433/jwks'],
        ];
    }

    #[DataProvider('unpinnedHostProvider')]
    public function testRefusesAHostTheValidatorDidNotPin(string $url): void
    {
        $blocked = $this->sendExpectingBlock(
            $this->client(validator: new SsrfSafeUrlValidator(['https'], resolveDns: false)),
            new Request('GET', $url),
        );

        $this->assertSame(SsrfBlockReason::UnpinnedHost, $blocked->reason);
        $this->assertCount(0, $this->recorder->sent);
    }

    /**
     * @return array<string, array{string, list<string>, SsrfBlockReason}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function blockedProvider(): array
    {
        return [
            'http scheme' => [
                'http://idp.example.com/jwks',
                ['93.184.215.14'],
                SsrfBlockReason::DisallowedScheme,
            ],
            'loopback literal' => ['https://127.0.0.1/jwks', [], SsrfBlockReason::Loopback],
            'metadata host' => ['https://metadata.google.internal/', [], SsrfBlockReason::CloudMetadata],
            'resolves to a private address' => [
                'https://idp.example.com/jwks',
                ['10.0.0.5'],
                SsrfBlockReason::DnsUnsafe,
            ],
            'one private address among public ones' => [
                'https://idp.example.com/jwks',
                ['93.184.215.14', '169.254.169.254'],
                SsrfBlockReason::DnsUnsafe,
            ],
            'does not resolve' => ['https://idp.example.com/jwks', [], SsrfBlockReason::DnsUnresolvable],
            'userinfo' => [
                'https://user:pass@idp.example.com/jwks',
                ['93.184.215.14'],
                SsrfBlockReason::Userinfo,
            ],
        ];
    }

    public function testEveryValidatorReasonHasABlockReason(): void
    {
        $constants = (new \ReflectionClass(SsrfSafeUrlValidator::class))->getConstants();
        $reasons = array_filter(
            $constants,
            static fn(string $name): bool => str_starts_with($name, 'REASON_'),
            ARRAY_FILTER_USE_KEY,
        );

        $this->assertNotSame([], $reasons);
        foreach ($reasons as $name => $reason) {
            $this->assertIsString($reason);
            $this->assertNotNull(SsrfBlockReason::tryFrom($reason), $name . ' has no SsrfBlockReason case');
        }
    }

    /**
     * @param list<string> $ipv4
     */
    #[DataProvider('blockedProvider')]
    public function testBlocksBeforeSending(string $url, array $ipv4, SsrfBlockReason $reason): void
    {
        $request = new Request('GET', $url);

        $blocked = $this->sendExpectingBlock($this->client($ipv4), $request);

        $this->assertSame($reason, $blocked->reason);
        $this->assertSame('Outbound request blocked: ' . $reason->value, $blocked->getMessage());
        $this->assertSame($request, $blocked->getRequest());
        $this->assertCount(0, $this->recorder->sent);
    }

    /**
     * @return array<string, array{string, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function mismatchedPinProvider(): array
    {
        return [
            'different host' => ['other.example.com', 443],
            'different port' => ['idp.example.com', 8443],
        ];
    }

    #[DataProvider('mismatchedPinProvider')]
    public function testBlocksWhenThePinDoesNotMatchTheRequestTarget(string $host, int $port): void
    {
        $validator = new class ($host, $port) extends SsrfSafeUrlValidator {
            public function __construct(private readonly string $pinHost, private readonly int $pinPort)
            {
                parent::__construct(['https']);
            }

            public function validateAndPin(string $url): array
            {
                return [
                    'reason' => null,
                    'host' => $this->pinHost,
                    'port' => $this->pinPort,
                    'scheme' => 'https',
                    'ips' => ['93.184.215.14'],
                ];
            }
        };

        $blocked = $this->sendExpectingBlock(
            $this->client(validator: $validator),
            new Request('GET', 'https://idp.example.com/jwks'),
        );

        $this->assertSame(SsrfBlockReason::TargetMismatch, $blocked->reason);
        $this->assertCount(0, $this->recorder->sent);
    }
}
