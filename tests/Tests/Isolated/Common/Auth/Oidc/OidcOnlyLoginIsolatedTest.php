<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc;

use OpenEMR\Common\Auth\AuthEvent;
use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Auth\Oidc\Event\OidcProviderReadinessEvent;
use OpenEMR\Common\Auth\Oidc\OidcOnlyLogin;
use OpenEMR\Common\Auth\Oidc\OidcProviderReadiness;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class OidcOnlyLoginIsolatedTest extends TestCase
{
    private EventDispatcher $dispatcher;
    private EventAuditLogger&MockObject $auditLogger;

    protected function setUp(): void
    {
        $this->dispatcher = new EventDispatcher();
        $this->auditLogger = $this->createMock(EventAuditLogger::class);
    }

    #[Test]
    #[DataProvider('everyFirstFactor')]
    public function admitsEverySignInWhileOidcOnlyLoginIsOff(FirstFactor $firstFactor): void
    {
        $this->providerIsReady();
        $this->auditLogger->expects(self::never())->method('logAuthFailure');

        self::assertTrue($this->login(localLoginDisabled: false)->admits($firstFactor, 'user'));
    }

    /**
     * @return array<string, array{FirstFactor}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function everyFirstFactor(): array
    {
        return array_combine(
            array_map(static fn (FirstFactor $factor): string => $factor->value, FirstFactor::cases()),
            array_map(static fn (FirstFactor $factor): array => [$factor], FirstFactor::cases()),
        );
    }

    #[Test]
    public function admitsOidcSignInWhileOidcOnlyLoginIsInForce(): void
    {
        $this->providerIsReady();
        $this->auditLogger->expects(self::never())->method('logAuthFailure');

        self::assertTrue($this->login()->admits(FirstFactor::Oidc, null));
    }

    #[Test]
    #[DataProvider('localFirstFactors')]
    public function refusesAndAuditsLocalSignInWhileOidcOnlyLoginIsInForce(FirstFactor $firstFactor): void
    {
        $this->providerIsReady();
        $this->auditLogger->expects(self::once())->method('logAuthFailure')->with(
            self::callback(static fn (AuthEvent $event): bool => $event->value === AuthEvent::login()->value),
            'user',
            '',
            'local sign-in refused, OIDC-only login is on',
        );

        self::assertFalse($this->login()->admits($firstFactor, 'user'));
    }

    /**
     * @return array<string, array{FirstFactor}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function localFirstFactors(): array
    {
        return [
            'password' => [FirstFactor::Password],
            'google' => [FirstFactor::GoogleSignIn],
        ];
    }

    #[Test]
    public function failsOpenAndWarnsWhileOidcLoginIsOff(): void
    {
        $this->providerIsReady();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('not in force'),
            ['authUser' => 'user', 'firstFactor' => 'password'],
        );
        $this->auditLogger->expects(self::never())->method('logAuthFailure');

        self::assertTrue($this->login(oidcEnabled: false, logger: $logger)->admits(FirstFactor::Password, 'user'));
    }

    #[Test]
    public function failsOpenWhenNoProviderIsReady(): void
    {
        $this->dispatcher->addListener(OidcProviderReadinessEvent::EVENT_NAME, static function (): void {
        });
        $this->auditLogger->expects(self::never())->method('logAuthFailure');

        self::assertTrue($this->login()->admits(FirstFactor::Password, 'user'));
    }

    #[Test]
    public function capsTheUserNameItLogs(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::anything(),
            ['authUser' => str_repeat('a', 64) . '…', 'firstFactor' => 'google'],
        );

        self::assertTrue($this->login(logger: $logger)->admits(FirstFactor::GoogleSignIn, str_repeat('a', 65)));
    }

    private function providerIsReady(): void
    {
        $this->dispatcher->addListener(
            OidcProviderReadinessEvent::EVENT_NAME,
            static fn (OidcProviderReadinessEvent $event) => $event->markReady(),
        );
    }

    private function login(
        bool $localLoginDisabled = true,
        bool $oidcEnabled = true,
        LoggerInterface $logger = new NullLogger(),
    ): OidcOnlyLogin {
        return new OidcOnlyLogin(
            new OEGlobalsBag([
                OidcOnlyLogin::LOCAL_LOGIN_DISABLED => $localLoginDisabled ? '1' : '0',
                OidcOnlyLogin::OIDC_ENABLED => $oidcEnabled ? '1' : '0',
            ]),
            new OidcProviderReadiness($this->dispatcher, new NullLogger()),
            $logger,
            $this->auditLogger,
        );
    }
}
