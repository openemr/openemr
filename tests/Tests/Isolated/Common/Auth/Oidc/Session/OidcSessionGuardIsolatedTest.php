<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc\Session;

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Auth\Oidc\Event\OidcLogoutEvent;
use OpenEMR\Common\Auth\Oidc\Identity\NormalizedIdentity;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionGuard;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionHelper;
use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationCheckerInterface;
use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class OidcSessionGuardIsolatedTest extends TestCase
{
    private EventDispatcher $dispatcher;
    private Session $session;

    protected function setUp(): void
    {
        $this->dispatcher = new EventDispatcher();
        $this->session = new Session(new MockArraySessionStorage());
    }

    #[Test]
    public function leavesOtherSessionsAlone(): void
    {
        $this->session->set('authUser', 'admin');

        self::assertNull($this->guard(now: 5000)->endReason($this->session));
    }

    #[Test]
    public function keepsASessionWithALiveToken(): void
    {
        $this->signedInWithOidc(expiresAt: 2000);

        self::assertNull($this->guard(now: 1999)->endReason($this->session));
    }

    #[Test]
    public function endsASessionWhoseTokenExpired(): void
    {
        $this->signedInWithOidc(expiresAt: 2000);

        self::assertSame('OIDC token expired, so force logout', $this->guard(now: 2000)->endReason($this->session));
    }

    #[Test]
    public function endsASessionWithoutAnExpiry(): void
    {
        $this->signedInWithOidc(expiresAt: 2000);
        $this->session->remove('oidc_token_expiry');

        self::assertSame('OIDC token expired, so force logout', $this->guard(now: 1000)->endReason($this->session));
    }

    #[Test]
    public function endsASessionWhoseTokenWasRevoked(): void
    {
        $this->signedInWithOidc(expiresAt: 2000);

        self::assertSame('OIDC token revoked, so force logout', $this->guard(now: 1000, revoked: true)->endReason($this->session));
    }

    #[Test]
    public function signOutTellsModulesAndForgetsTheToken(): void
    {
        $this->signedInWithOidc(expiresAt: 2000);
        $events = [];
        $this->dispatcher->addListener(OidcLogoutEvent::EVENT_NAME, static function (OidcLogoutEvent $event) use (&$events): void {
            $events[] = $event;
        });

        $this->guard(now: 1000)->signOut($this->session);

        self::assertCount(1, $events);
        self::assertSame('https://idp.example', $events[0]->issuer);
        self::assertSame('subject', $events[0]->subject);
        self::assertSame('doctor', $events[0]->username);
        self::assertSame('revocation-key', $events[0]->revocationKey);
        self::assertFalse((new OidcSessionHelper($this->session))->isOidcSession());
    }

    #[Test]
    public function signOutOfAnotherSessionDispatchesNothing(): void
    {
        $this->session->set('authUser', 'admin');
        $this->dispatcher->addListener(OidcLogoutEvent::EVENT_NAME, static function (): never {
            self::fail('Only a session an OIDC sign-in started has a provider to sign out of');
        });

        $this->guard(now: 1000)->signOut($this->session);

        self::assertSame(['authUser' => 'admin'], $this->session->all());
    }

    private function guard(int $now, bool $revoked = false): OidcSessionGuard
    {
        $revocations = $this->createStub(TokenRevocationCheckerInterface::class);
        $revocations->method('isRevoked')->willReturn($revoked);
        return new OidcSessionGuard($this->dispatcher, $revocations, new FrozenClock(new \DateTimeImmutable('@' . $now)));
    }

    private function signedInWithOidc(int $expiresAt): void
    {
        $this->session->set('authUser', 'doctor');
        (new OidcSessionHelper($this->session))->setTokenMetadata(
            new ValidatedToken(
                new NormalizedIdentity('subject', 'https://idp.example'),
                [],
                new \DateTimeImmutable('@' . $expiresAt),
                null,
                'revocation-key',
            ),
            'client',
        );
    }
}
