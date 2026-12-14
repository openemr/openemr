<?php

/**
 * Isolated tests for MicrosoftOAuthTokenProvider
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Email\Smtp;

use DateTimeImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Lcobucci\Clock\FrozenClock;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use OpenEMR\Services\Email\Smtp\MicrosoftOAuthSettings;
use OpenEMR\Services\Email\Smtp\MicrosoftOAuthTokenProvider;
use OpenEMR\Services\Email\Smtp\SmtpOAuthException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;

final class MicrosoftOAuthTokenProviderTest extends TestCase
{
    private const TENANT = '11111111-2222-3333-4444-555555555555';
    private const CLIENT = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
    private const SECRET = 's3cr3t~value+with/odd=chars';
    private const MAILBOX = 'staff@example.org';

    private QueuedHttpClient $http;

    private FrozenClock $clock;

    private TestHandler $log;

    protected function setUp(): void
    {
        $this->http = new QueuedHttpClient();
        $this->log = new TestHandler();
        $this->clock = new FrozenClock(new DateTimeImmutable('2026-12-03 12:00:00 UTC'));
    }

    public function testAsksMicrosoftForAClientCredentialsToken(): void
    {
        $provider = $this->provider(self::tokenResponse('token-one'));

        $provider->getOauth64();

        self::assertSame(1, $this->requestCount());
        $request = $this->http->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame(
            'https://login.microsoftonline.com/' . self::TENANT . '/oauth2/v2.0/token',
            (string) $request->getUri(),
        );
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        parse_str((string) $request->getBody(), $form);
        self::assertSame([
            'grant_type' => 'client_credentials',
            'client_id' => self::CLIENT,
            'client_secret' => self::SECRET,
            'scope' => 'https://outlook.office365.com/.default',
        ], $form);
    }

    public function testReturnsTheSaslXoauth2String(): void
    {
        $provider = $this->provider(self::tokenResponse('token-one'));

        self::assertSame(
            "user=staff@example.org\x01auth=Bearer token-one\x01\x01",
            base64_decode($provider->getOauth64(), true),
        );
    }

    public function testReusesTheTokenUntilShortlyBeforeItExpires(): void
    {
        $provider = $this->provider(
            self::tokenResponse('token-one', 3600),
            self::tokenResponse('token-two', 3600),
        );

        $first = $provider->getOauth64();
        // One second before the refresh point: 3600 s less the 300 s margin.
        $this->clock->setTo(new DateTimeImmutable('2026-12-03 12:54:59 UTC'));
        self::assertSame($first, $provider->getOauth64());
        self::assertSame(1, $this->requestCount());

        $this->clock->setTo(new DateTimeImmutable('2026-12-03 12:55:00 UTC'));
        self::assertStringContainsString('token-two', self::decode($provider->getOauth64()));
        self::assertSame(2, $this->requestCount());
    }

    public function testDoesNotCacheATokenThatExpiresInsideTheMargin(): void
    {
        $provider = $this->provider(
            self::tokenResponse('token-one', 60),
            self::tokenResponse('token-two', 60),
        );

        self::assertStringContainsString('token-one', self::decode($provider->getOauth64()));
        self::assertStringContainsString('token-two', self::decode($provider->getOauth64()));
    }

    public function testAcceptsExpiresInAsAString(): void
    {
        $provider = $this->provider(new Response(200, [], '{"access_token":"token-one","expires_in":"3600"}'));

        $provider->getOauth64();
        $provider->getOauth64();

        self::assertSame(1, $this->requestCount());
    }

    #[DataProvider('refusalProvider')]
    public function testRefusalIsLoggedWithMicrosoftsReasonAndThrown(Response $response, ?string $error): void
    {
        $provider = $this->provider($response);

        try {
            $provider->getOauth64();
            self::fail('Expected SmtpOAuthException');
        } catch (SmtpOAuthException $e) {
            // What the caller may show the user names neither the secret nor Microsoft's text.
            self::assertStringNotContainsString(self::SECRET, $e->getMessage());
            self::assertStringNotContainsString('AADSTS', $e->getMessage());
        }

        $records = $this->log->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Error, $records[0]->level);
        self::assertSame($error, $records[0]->context['error'] ?? null);
        self::assertSame($response->getStatusCode(), $records[0]->context['http_status'] ?? null);
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($records[0]->context));
    }

    /**
     * @return array<string, array{Response, ?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusalProvider(): array
    {
        return [
            'expired client secret' => [
                new Response(401, [], (string) json_encode([
                    'error' => 'invalid_client',
                    'error_description' => 'AADSTS7000222: The provided client secret keys for app are expired.',
                ])),
                'invalid_client',
            ],
            'unknown tenant' => [
                new Response(400, [], (string) json_encode([
                    'error' => 'invalid_request',
                    'error_description' => 'AADSTS90002: Tenant not found.',
                ])),
                'invalid_request',
            ],
            'server error with an html body' => [new Response(503, [], '<html>Service Unavailable</html>'), null],
            'ok status without a token' => [new Response(200, [], '{"token_type":"Bearer"}'), null],
            'ok status without a lifetime' => [new Response(200, [], '{"access_token":"token-one"}'), null],
            'ok status with an empty token' => [new Response(200, [], '{"access_token":"","expires_in":3600}'), null],
            'ok status with a json string' => [new Response(200, [], '"nope"'), null],
        ];
    }

    public function testAFailedRequestIsNotCached(): void
    {
        $provider = $this->provider(new Response(503), self::tokenResponse('token-one'));

        try {
            $provider->getOauth64();
            self::fail('Expected SmtpOAuthException');
        } catch (SmtpOAuthException) {
            // expected
        }

        self::assertStringContainsString('token-one', self::decode($provider->getOauth64()));
    }

    public function testNetworkFailureIsLoggedAndThrownWithTheCause(): void
    {
        $cause = new ConnectException('Connection refused', new Request('POST', 'https://login.microsoftonline.com/'));
        $provider = $this->provider($cause);

        try {
            $provider->getOauth64();
            self::fail('Expected SmtpOAuthException');
        } catch (SmtpOAuthException $e) {
            self::assertSame($cause, $e->getPrevious());
        }

        $records = $this->log->getRecords();
        self::assertCount(1, $records);
        self::assertSame($cause, $records[0]->context['exception'] ?? null);
    }

    private static function tokenResponse(string $token, int $expiresIn = 3599): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'token_type' => 'Bearer',
            'expires_in' => $expiresIn,
            'ext_expires_in' => $expiresIn,
            'access_token' => $token,
        ]));
    }

    /**
     * Counted through a method so PHPStan does not carry the count from one
     * assertion to the next across calls that send another request.
     */
    private function requestCount(): int
    {
        return count($this->http->requests);
    }

    private static function decode(string $oauth64): string
    {
        $decoded = base64_decode($oauth64, true);
        self::assertIsString($decoded);
        return $decoded;
    }

    private function provider(Response|ClientExceptionInterface ...$answers): MicrosoftOAuthTokenProvider
    {
        $this->http = new QueuedHttpClient(...$answers);
        $factory = new HttpFactory();

        return new MicrosoftOAuthTokenProvider(
            new MicrosoftOAuthSettings(self::TENANT, self::CLIENT, self::SECRET, self::MAILBOX),
            $this->http,
            $factory,
            $factory,
            $this->clock,
            new Logger('test', [$this->log]),
        );
    }
}
