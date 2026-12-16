<?php

/**
 * Isolated tests for MicrosoftOAuthSettings
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Email\Smtp;

use DomainException;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Services\Email\Smtp\MicrosoftOAuthSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\ParameterBag;

final class MicrosoftOAuthSettingsTest extends TestCase
{
    private const TENANT = '11111111-2222-3333-4444-555555555555';
    private const CLIENT = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

    #[DataProvider('tenantProvider')]
    public function testTenantIsADirectoryIdOrDomainName(string $tenant, bool $valid): void
    {
        if (!$valid) {
            $this->expectException(DomainException::class);
        }

        $settings = new MicrosoftOAuthSettings($tenant, self::CLIENT, 'secret', 'staff@example.org');

        self::assertSame($tenant, $settings->tenantId);
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function tenantProvider(): array
    {
        return [
            'directory id' => [self::TENANT, true],
            'domain name' => ['example.onmicrosoft.com', true],
            'empty' => ['', false],
            'path traversal' => ['../common', false],
            'slash' => ['example.org/oauth2', false],
            'query' => ['example.org?x=1', false],
            'space' => ['example org', false],
            'trailing dot' => ['example.org.', false],
        ];
    }

    #[DataProvider('missingValueProvider')]
    public function testEveryValueIsRequired(string $clientId, string $secret, string $mailbox): void
    {
        $this->expectException(DomainException::class);

        new MicrosoftOAuthSettings(self::TENANT, $clientId, $secret, $mailbox);
    }

    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function missingValueProvider(): array
    {
        return [
            'no client id' => ['', 'secret', 'staff@example.org'],
            'no secret' => [self::CLIENT, '', 'staff@example.org'],
            'no mailbox' => [self::CLIENT, 'secret', ''],
            'mailbox with the XOAUTH2 separator' => [self::CLIENT, 'secret', "staff@example.org\x01auth=Bearer x"],
        ];
    }

    public function testFromGlobalsDecryptsTheSecretAndTrimsTheRest(): void
    {
        $crypto = $this->createMock(CryptoInterface::class);
        $crypto->expects(self::once())
            ->method('decryptFromDatabase')
            ->with('stored-ciphertext')
            ->willReturn('the-secret');

        $settings = MicrosoftOAuthSettings::fromGlobals(new ParameterBag([
            'SMTP_OAUTH_TENANT_ID' => ' ' . self::TENANT . ' ',
            'SMTP_OAUTH_CLIENT_ID' => self::CLIENT . "\n",
            'SMTP_OAUTH_CLIENT_SECRET' => 'stored-ciphertext',
            'SMTP_USER' => ' staff@example.org',
        ]), $crypto);

        self::assertSame(self::TENANT, $settings->tenantId);
        self::assertSame(self::CLIENT, $settings->clientId);
        self::assertSame('the-secret', $settings->clientSecret);
        self::assertSame('staff@example.org', $settings->mailbox);
    }

    public function testFromGlobalsDoesNotDecryptAnEmptySecret(): void
    {
        $crypto = $this->createMock(CryptoInterface::class);
        $crypto->expects(self::never())->method('decryptFromDatabase');

        $this->expectException(DomainException::class);

        MicrosoftOAuthSettings::fromGlobals(new ParameterBag([
            'SMTP_OAUTH_TENANT_ID' => self::TENANT,
            'SMTP_OAUTH_CLIENT_ID' => self::CLIENT,
            'SMTP_USER' => 'staff@example.org',
        ]), $crypto);
    }

    public function testFingerprintFollowsEveryValueAndHidesTheSecret(): void
    {
        $settings = new MicrosoftOAuthSettings(self::TENANT, self::CLIENT, 'secret-one', 'staff@example.org');
        $same = new MicrosoftOAuthSettings(self::TENANT, self::CLIENT, 'secret-one', 'staff@example.org');
        $newSecret = new MicrosoftOAuthSettings(self::TENANT, self::CLIENT, 'secret-two', 'staff@example.org');
        $otherMailbox = new MicrosoftOAuthSettings(self::TENANT, self::CLIENT, 'secret-one', 'billing@example.org');

        self::assertSame($settings->fingerprint(), $same->fingerprint());
        self::assertNotSame($settings->fingerprint(), $newSecret->fingerprint());
        self::assertNotSame($settings->fingerprint(), $otherMailbox->fingerprint());
        self::assertStringNotContainsString('secret-one', $settings->fingerprint());
    }
}
