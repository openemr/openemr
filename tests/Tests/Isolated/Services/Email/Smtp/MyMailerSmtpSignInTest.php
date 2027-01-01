<?php

/**
 * Isolated tests for how MyMailer signs in to SMTP: by password, or by
 * Microsoft 365 OAuth 2.0 against a local SMTP fixture.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Email\Smtp;

use GuzzleHttp\Psr7\Response;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Email\MyMailer;
use OpenEMR\Services\Email\Smtp\MicrosoftOAuthTokenProvider;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use Symfony\Component\Process\Process;

#[BackupGlobals(true)]
final class MyMailerSmtpSignInTest extends TestCase
{
    private const SERVER = __DIR__ . '/fixtures/xoauth2-smtp-server.php';
    private const TENANT = '11111111-2222-3333-4444-555555555555';
    private const MAILBOX = 'staff@example.org';

    private QueuedHttpClient $tokenEndpoint;

    /** A client ID no other test has used, so no token provider is shared between tests */
    private string $clientId;

    private ?Process $server = null;

    protected function setUp(): void
    {
        $this->tokenEndpoint = new QueuedHttpClient();
        $this->clientId = 'client-' . bin2hex(random_bytes(8));

        $globals = OEGlobalsBag::getInstance();
        $globals->set('EMAIL_METHOD', 'SMTP');
        $globals->set('SMTP_HOST', '127.0.0.1');
        $globals->set('SMTP_PORT', 1);
        $globals->set('SMTP_SECURE', '');
        $globals->set('SMTP_USER', self::MAILBOX);
        $globals->set('SMTP_Auth', true);
        $globals->set('SMTP_PASS', 'stored-password');
        $globals->set('SMTP_AUTH_METHOD', 'microsoft_oauth');
        $globals->set('SMTP_OAUTH_TENANT_ID', self::TENANT);
        $globals->set('SMTP_OAUTH_CLIENT_ID', $this->clientId);
        $globals->set('SMTP_OAUTH_CLIENT_SECRET', 'stored-secret');

        $crypto = $this->createStub(CryptoInterface::class);
        $crypto->method('decryptFromDatabase')->willReturnCallback(
            static fn(?string $stored): string => 'decrypted:' . $stored,
        );
        ServiceContainer::override(CryptoInterface::class, $crypto);
    }

    protected function tearDown(): void
    {
        $this->server?->stop(0);
        $this->server = null;
        ServiceContainer::reset();
    }

    /**
     * @param array<string, string> $settings globals that differ from a complete OAuth setup
     */
    #[DataProvider('configuredProvider')]
    public function testIsConfigured(array $settings, bool $expected): void
    {
        foreach ($settings as $name => $value) {
            OEGlobalsBag::getInstance()->set($name, $value);
        }

        self::assertSame($expected, MyMailer::isConfigured());
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function configuredProvider(): array
    {
        return [
            'oauth, everything set' => [[], true],
            'oauth needs no password' => [['SMTP_PASS' => ''], true],
            'oauth without a tenant' => [['SMTP_OAUTH_TENANT_ID' => ''], false],
            'oauth without a client id' => [['SMTP_OAUTH_CLIENT_ID' => ''], false],
            'oauth without a client secret' => [['SMTP_OAUTH_CLIENT_SECRET' => ''], false],
            'oauth without a mailbox' => [['SMTP_USER' => '', 'SMTP_Auth' => ''], false],
            'password, everything set' => [['SMTP_AUTH_METHOD' => 'password'], true],
            'password needs no oauth settings' => [
                ['SMTP_AUTH_METHOD' => 'password', 'SMTP_OAUTH_TENANT_ID' => '', 'SMTP_OAUTH_CLIENT_SECRET' => ''],
                true,
            ],
            'password without a password' => [['SMTP_AUTH_METHOD' => 'password', 'SMTP_PASS' => ''], false],
            'method never saved means password' => [['SMTP_AUTH_METHOD' => '', 'SMTP_PASS' => ''], false],
            'no sign-in at all' => [
                ['SMTP_AUTH_METHOD' => 'password', 'SMTP_USER' => '', 'SMTP_Auth' => '', 'SMTP_PASS' => ''],
                true,
            ],
        ];
    }

    public function testPasswordSignInIsUnchanged(): void
    {
        OEGlobalsBag::getInstance()->set('SMTP_AUTH_METHOD', 'password');

        $mail = new MyMailer();

        self::assertSame('smtp', $mail->Mailer);
        self::assertTrue($mail->SMTPAuth);
        self::assertSame(self::MAILBOX, $mail->Username);
        self::assertSame('decrypted:stored-password', $mail->Password);
        self::assertSame('', $mail->AuthType);
        self::assertSame('', $mail->SMTPSecure, 'password mode keeps the SMTP Security Protocol as set');
        self::assertNull(self::tokenProviderOf($mail));
    }

    public function testOAuthSignInSetsXoauth2AndLeavesThePasswordAlone(): void
    {
        $this->tokenEndpoint();

        $mail = new MyMailer();

        self::assertTrue($mail->SMTPAuth);
        self::assertSame('XOAUTH2', $mail->AuthType);
        self::assertSame(self::MAILBOX, $mail->Username);
        self::assertSame('', $mail->Password);
        self::assertInstanceOf(MicrosoftOAuthTokenProvider::class, self::tokenProviderOf($mail));
        self::assertSame([], $this->tokenEndpoint->requests, 'building a mailer must not call Microsoft');
    }

    #[DataProvider('encryptionProvider')]
    public function testOAuthSignInAlwaysEncryptsTheConnection(string $setting, string $expected): void
    {
        OEGlobalsBag::getInstance()->set('SMTP_SECURE', $setting);
        $this->tokenEndpoint();

        self::assertSame($expected, (new MyMailer())->SMTPSecure);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function encryptionProvider(): array
    {
        return [
            'None becomes STARTTLS' => ['', 'tls'],
            'TLS stays STARTTLS' => ['tls', 'tls'],
            'SSL stays implicit TLS' => ['ssl', 'ssl'],
        ];
    }

    public function testNoTokenIsRequestedOrSentWhenTheServerDoesNotOfferTls(): void
    {
        $this->tokenEndpoint(self::tokenResponse('token-one'));
        $this->startServer("user=staff@example.org\x01auth=Bearer token-one\x01\x01", 'plain');

        self::assertFalse($this->send(new MyMailer()));

        self::assertSame([], $this->serverReport(), 'the mailer must hang up before AUTH');
        self::assertSame([], $this->tokenEndpoint->requests);
    }

    public function testMailersInOneProcessShareATokenProvider(): void
    {
        $this->tokenEndpoint();

        $first = self::tokenProviderOf(new MyMailer());
        self::assertInstanceOf(MicrosoftOAuthTokenProvider::class, $first);
        self::assertSame($first, self::tokenProviderOf(new MyMailer()));

        // A changed setting (here a rotated secret) must not keep using the old provider.
        OEGlobalsBag::getInstance()->set('SMTP_OAUTH_CLIENT_SECRET', 'rotated-secret');
        self::assertNotSame($first, self::tokenProviderOf(new MyMailer()));
    }

    public function testIncompleteOAuthSettingsAreLoggedAndTheSendFailsWithoutThrowing(): void
    {
        OEGlobalsBag::getInstance()->set('SMTP_OAUTH_TENANT_ID', 'not a tenant');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');
        ServiceContainer::override(LoggerInterface::class, $logger);
        $this->startServer('unused');

        $mail = new MyMailer();

        self::assertNull(self::tokenProviderOf($mail));
        self::assertFalse($this->send($mail));
    }

    public function testAnUnreadableClientSecretIsLoggedAndTheSendFailsWithoutThrowing(): void
    {
        $failure = new CryptoGenException('decryption failed');
        $crypto = $this->createStub(CryptoInterface::class);
        $crypto->method('decryptFromDatabase')->willThrowException($failure);
        ServiceContainer::override(CryptoInterface::class, $crypto);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(self::isString(), ['exception' => $failure]);
        ServiceContainer::override(LoggerInterface::class, $logger);
        $this->tokenEndpoint();
        $this->startServer('unused');

        $mail = new MyMailer();

        self::assertNull(self::tokenProviderOf($mail));
        self::assertFalse($this->send($mail));
        self::assertSame([], $this->tokenEndpoint->requests);
    }

    public function testSendsThroughXoauth2(): void
    {
        $this->tokenEndpoint(self::tokenResponse('token-one'));
        $this->startServer("user=staff@example.org\x01auth=Bearer token-one\x01\x01");

        self::assertTrue($this->send(new MyMailer()));

        self::assertSame(
            ['tls on', 'auth ok', 'from ' . self::MAILBOX, 'to patient@example.net', 'message accepted'],
            $this->serverReport(),
        );
        self::assertCount(1, $this->tokenEndpoint->requests);
        parse_str((string) $this->tokenEndpoint->requests[0]->getBody(), $form);
        self::assertSame($this->clientId, $form['client_id'] ?? null);
        self::assertSame('decrypted:stored-secret', $form['client_secret'] ?? null);
    }

    public function testSendFailsWithoutThrowingWhenTheServerRefusesTheToken(): void
    {
        $this->tokenEndpoint(self::tokenResponse('token-for-another-mailbox'));
        $this->startServer("user=staff@example.org\x01auth=Bearer token-one\x01\x01");

        self::assertFalse($this->send(new MyMailer()));

        self::assertSame(['tls on', 'auth refused'], $this->serverReport());
    }

    public function testSendFailsWithoutThrowingWhenMicrosoftIssuesNoToken(): void
    {
        $this->tokenEndpoint(new Response(401, [], '{"error":"invalid_client"}'));
        $this->startServer('unused');
        ServiceContainer::override(LoggerInterface::class, $this->createStub(LoggerInterface::class));

        $mail = new MyMailer();

        self::assertFalse($this->send($mail));
        self::assertSame(['tls on'], $this->serverReport());
        self::assertNotSame('', $mail->ErrorInfo);
    }

    private static function tokenResponse(string $token): Response
    {
        return new Response(200, [], (string) json_encode(['access_token' => $token, 'expires_in' => 3599]));
    }

    private function tokenEndpoint(Response ...$responses): void
    {
        $this->tokenEndpoint = new QueuedHttpClient(...$responses);
        ServiceContainer::override(ClientInterface::class, $this->tokenEndpoint);
    }

    /**
     * PHPMailer documents getOAuth() as never null, though it is until
     * setOAuth() is called, so read the property itself.
     */
    private static function tokenProviderOf(MyMailer $mail): mixed
    {
        return (new ReflectionProperty(PHPMailer::class, 'oauth'))->getValue($mail);
    }

    private function send(MyMailer $mail): bool
    {
        $mail->Timeout = 5;
        // The fixture's certificate is self-signed and made per run.
        $mail->SMTPOptions = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]];
        $mail->setFrom(self::MAILBOX);
        $mail->addAddress('patient@example.net');
        $mail->Subject = 'Test';
        $mail->Body = 'Test message';

        return $mail->send();
    }

    /**
     * @param 'starttls'|'plain' $tls whether the fake server offers STARTTLS
     */
    private function startServer(string $acceptedXoauth2, string $tls = 'starttls'): void
    {
        $server = new Process([PHP_BINARY, self::SERVER, $acceptedXoauth2, $tls]);
        $server->start();

        $port = null;
        $findPort = function () use ($server, &$port): bool {
            if (preg_match('/^port (\d+)\R/m', $server->getOutput(), $m) === 1) {
                $port = $m[1];
            }
            return $port !== null;
        };
        // start() can read the port line before waitUntil() runs, and
        // waitUntil() only sees output that arrives after it is called.
        if (!$findPort()) {
            $server->waitUntil($findPort);
        }
        self::assertIsString($port, 'fake SMTP server did not start: ' . $server->getErrorOutput());
        OEGlobalsBag::getInstance()->set('SMTP_PORT', $port);
        $this->server = $server;
    }

    /**
     * @return list<string> what the fake server saw, after its port line
     */
    private function serverReport(): array
    {
        self::assertInstanceOf(Process::class, $this->server);
        $this->server->wait();
        $lines = preg_split('/\R/', trim($this->server->getOutput()));
        self::assertIsArray($lines);

        return array_slice($lines, 1);
    }
}
