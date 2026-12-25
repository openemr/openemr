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

use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\Oidc\Event\OidcLoginRequestEvent;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Identity\NormalizedIdentity;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionHelper;
use OpenEMR\Common\Auth\Oidc\Session\OidcSignIn;
use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use OpenEMR\Common\Csrf\CsrfUtils;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class OidcSignInIsolatedTest extends TestCase
{
    private const ISSUER = 'https://idp.example';
    private const SUBJECT = 'subject';

    private EventDispatcher $dispatcher;
    private AuthUtils&MockObject $authUtils;
    private Session $session;

    protected function setUp(): void
    {
        $this->dispatcher = new EventDispatcher();
        $this->authUtils = $this->createMock(AuthUtils::class);
        $this->session = new Session(new MockArraySessionStorage());
        CsrfUtils::setupCsrfKey($this->session);
    }

    #[Test]
    public function signsInTheUserAListenerVouchesFor(): void
    {
        $this->authUtils->method('isExternalLoginAllowed')->with('OIDC failure')->willReturn(true);
        $this->authUtils->expects(self::once())->method('startOidcSession')
            ->with(self::callback(static fn (ExternalIdentityMapping $identity): bool => $identity->userId === 7))
            ->willReturn(true);
        $this->authUtils->expects(self::never())->method('logExternalLoginFailure');
        $this->vouchForTheToken();

        self::assertTrue($this->signIn()->attempt($this->loginPost(), $this->session));

        $helper = new OidcSessionHelper($this->session);
        self::assertTrue($helper->isOidcSession());
        self::assertSame(self::ISSUER, $helper->getIssuer());
        self::assertSame('client', $helper->getAudience());
        self::assertSame(self::SUBJECT, $helper->getSubject());
        self::assertSame(2000, $helper->getTokenExpiry());
        self::assertSame('revocation-key', $helper->getRevocationKey());
    }

    #[Test]
    public function handsTheTokenAndRequestToTheListener(): void
    {
        $this->authUtils->method('isExternalLoginAllowed')->willReturn(true);
        $seen = null;
        $this->dispatcher->addListener(
            OidcLoginRequestEvent::EVENT_NAME,
            static function (OidcLoginRequestEvent $event) use (&$seen): void {
                $seen = $event;
            },
        );
        $request = $this->loginPost();

        $this->signIn()->attempt($request, $this->session);

        self::assertInstanceOf(OidcLoginRequestEvent::class, $seen);
        self::assertSame('id.token', $seen->idToken);
        self::assertSame($request, $seen->request);
    }

    #[Test]
    public function refusesABlockedIpAddressBeforeAskingListeners(): void
    {
        $this->authUtils->method('isExternalLoginAllowed')->willReturn(false);
        $this->authUtils->expects(self::never())->method('startOidcSession');
        $this->failIfDispatched();

        self::assertFalse($this->signIn()->attempt($this->loginPost(), $this->session));
    }

    #[Test]
    public function refusesABadCsrfToken(): void
    {
        $this->authUtils->method('isExternalLoginAllowed')->willReturn(true);
        $this->authUtils->expects(self::never())->method('startOidcSession');
        $this->expectFailureLog('CSRF token validation failed');
        $this->failIfDispatched();

        self::assertFalse($this->signIn()->attempt($this->loginPost('wrong'), $this->session));
    }

    #[Test]
    public function refusesASessionWithoutACsrfKey(): void
    {
        $this->authUtils->method('isExternalLoginAllowed')->willReturn(true);
        $this->expectFailureLog('CSRF token validation failed');
        $this->failIfDispatched();
        $request = $this->loginPost();

        self::assertFalse($this->signIn()->attempt($request, new Session(new MockArraySessionStorage())));
    }

    #[Test]
    public function refusesATokenNoListenerTook(): void
    {
        $this->authUtils->method('isExternalLoginAllowed')->willReturn(true);
        $this->authUtils->expects(self::never())->method('startOidcSession');
        $this->expectFailureLog('ID token was not accepted');

        self::assertFalse($this->signIn()->attempt($this->loginPost(), $this->session));
        self::assertFalse((new OidcSessionHelper($this->session))->isOidcSession());
    }

    #[Test]
    public function refusesAnAccountTheChecksTurnDown(): void
    {
        $this->authUtils->method('isExternalLoginAllowed')->willReturn(true);
        $this->authUtils->method('startOidcSession')->willReturn(false);
        $this->vouchForTheToken();

        self::assertFalse($this->signIn()->attempt($this->loginPost(), $this->session));
        self::assertFalse((new OidcSessionHelper($this->session))->isOidcSession());
    }

    #[Test]
    public function aRefusedSignInKeepsTheTokenOfTheUserStillSignedIn(): void
    {
        $this->authUtils->method('isExternalLoginAllowed')->willReturn(true);
        $helper = new OidcSessionHelper($this->session);
        $helper->setTokenMetadata(
            new ValidatedToken(new NormalizedIdentity('earlier', self::ISSUER), [], new \DateTimeImmutable('@1500'), null, 'earlier-key'),
            'client',
        );

        self::assertFalse($this->signIn()->attempt($this->loginPost('wrong'), $this->session));

        self::assertSame('earlier', $helper->getSubject());
        self::assertSame(1500, $helper->getTokenExpiry());
    }

    #[Test]
    public function ignoresAPostWithoutAnIdToken(): void
    {
        $this->authUtils->expects(self::never())->method('isExternalLoginAllowed');
        $this->failIfDispatched();

        self::assertFalse($this->signIn()->attempt(Request::create('/', 'POST', []), $this->session));
    }

    private function signIn(): OidcSignIn
    {
        return new OidcSignIn($this->dispatcher, $this->authUtils);
    }

    private function loginPost(?string $csrfToken = null): Request
    {
        return Request::create('/interface/main/main_screen.php?auth=login', 'POST', [
            'new_login_session_management' => '1',
            OidcLoginRequestEvent::ID_TOKEN_FIELD => 'id.token',
            OidcLoginRequestEvent::CSRF_TOKEN_FIELD => $csrfToken ?? CsrfUtils::collectCsrfToken($this->session, OidcLoginRequestEvent::CSRF_SUBJECT),
        ]);
    }

    private function vouchForTheToken(): void
    {
        $this->dispatcher->addListener(
            OidcLoginRequestEvent::EVENT_NAME,
            static function (OidcLoginRequestEvent $event): void {
                $event->authenticate(
                    new ExternalIdentityMapping(7, self::ISSUER, self::SUBJECT),
                    new ValidatedToken(
                        new NormalizedIdentity(self::SUBJECT, self::ISSUER),
                        [],
                        new \DateTimeImmutable('@2000'),
                        null,
                        'revocation-key',
                    ),
                    'client',
                );
            },
        );
    }

    private function failIfDispatched(): void
    {
        $this->dispatcher->addListener(
            OidcLoginRequestEvent::EVENT_NAME,
            static function (): never {
                self::fail('No listener may see a refused sign-in');
            },
        );
    }

    private function expectFailureLog(string $reason): void
    {
        $this->authUtils->expects(self::once())->method('logExternalLoginFailure')->with('OIDC failure', $reason);
    }
}
