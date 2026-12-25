<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Auth\Oidc\Event\OidcLoginRequestEvent;
use OpenEMR\Common\Auth\Oidc\Identity\NormalizedIdentity;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionHelper;
use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use OpenEMR\Common\Auth\PendingMfaLogin;
use OpenEMR\Common\Auth\PreAuthModuleGate;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
final class PreAuthModuleGateTest extends TestCase
{
    private const LOGIN_URL = '/interface/main/main_screen.php?auth=login';

    public function testAPageThatSkipsAuthenticationLoadsModules(): void
    {
        $this->assertTrue($this->bootstrapsModules(Request::create('/portal/index.php'), $this->session(), ignoreAuth: true));
    }

    public function testASignedInSessionLoadsModules(): void
    {
        $session = $this->session();
        $session->set('authUser', 'admin');

        $this->assertTrue($this->bootstrapsModules(Request::create('/interface/main/tabs/main.php'), $session));
    }

    #[TestWith(['admin', false])]
    #[TestWith(['admin', true])]
    #[TestWith([null, false])]
    #[TestWith([null, true])]
    public function testSigningOutLoadsModulesOnlyForAnOidcSession(?string $authUser, bool $oidcSession): void
    {
        $session = $this->session();
        // A login held for its second factor has no authUser yet.
        $session->set('authUser', $authUser);
        if ($oidcSession) {
            (new OidcSessionHelper($session))->setTokenMetadata(
                new ValidatedToken(new NormalizedIdentity('subject', 'https://idp.example'), [], new \DateTimeImmutable('@2000'), null, 'key'),
                'client',
            );
        }

        $this->assertSame($oidcSession, $this->bootstrapsModules(Request::create('/interface/logout.php?auth=logout'), $session));
    }

    #[TestWith(['/interface/logout.php?auth=logout', false, true])]
    #[TestWith(['/interface/logout.php?auth[]=logout', false, false])]
    #[TestWith(['/interface/main/tabs/main.php', false, false])]
    #[TestWith(['/interface/main/main_screen.php?auth=logout', true, false])]
    public function testTheLoginPageNeverCountsAsASignOut(string $url, bool $pageHandlesLogin, bool $expected): void
    {
        $this->assertSame($expected, PreAuthModuleGate::isSignOut(Request::create($url), $pageHandlesLogin));
    }

    /**
     * @param array<string, string> $post
     */
    #[DataProvider('loginPostProvider')]
    public function testALoginPostLoadsModulesOnlyWithAFirstFactor(array $post, bool $expected): void
    {
        $request = Request::create(self::LOGIN_URL, 'POST', $post);

        $this->assertSame($expected, $this->bootstrapsModules($request, $this->session(), pageHandlesLogin: true));
    }

    /**
     * @param array<string, string> $post
     */
    #[TestWith([['new_login_session_management' => '1', 'authUser' => 'admin', 'clearPass' => 'pass']])]
    #[TestWith([['new_login_session_management' => '1', OidcLoginRequestEvent::ID_TOKEN_FIELD => 'token']])]
    public function testALoginPostToAnotherPageSkipsModules(array $post): void
    {
        $request = Request::create('/interface/main/tabs/main.php?auth=login', 'POST', $post);

        $this->assertFalse($this->bootstrapsModules($request, $this->session()));
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function loginPostProvider(): array
    {
        $marker = ['new_login_session_management' => '1'];
        return [
            'password' => [$marker + ['authUser' => 'admin', 'clearPass' => 'pass'], true],
            'oidc token' => [$marker + [OidcLoginRequestEvent::ID_TOKEN_FIELD => 'token'], true],
            'only the login marker' => [$marker, false],
            'empty oidc token' => [$marker + [OidcLoginRequestEvent::ID_TOKEN_FIELD => ''], false],
            'no login marker' => [['authUser' => 'admin', 'clearPass' => 'pass'], false],
        ];
    }

    public function testAnUnauthenticatedRequestSkipsModules(): void
    {
        $this->assertFalse($this->bootstrapsModules(Request::create('/interface/main/tabs/main.php'), $this->session()));
    }

    public function testAnEmptyUserNameIsNotSignedIn(): void
    {
        $session = $this->session();
        $session->set('authUser', '');

        $this->assertFalse($this->bootstrapsModules(Request::create('/interface/main/tabs/main.php'), $session));
    }

    public function testAnAnswerToTheHeldChallengeLoadsModules(): void
    {
        [$session, $answer] = $this->heldLoginAndAnswer();

        $this->assertTrue($this->bootstrapsModules($answer, $session, pageHandlesLogin: true));
    }

    public function testOnlyTheChallengePageResumesTheHeldLogin(): void
    {
        [$session, $answer] = $this->heldLoginAndAnswer();

        $this->assertFalse($this->bootstrapsModules($answer, $session));
    }

    public function testAnAnswerToAnotherChallengeSkipsModules(): void
    {
        [$session] = $this->heldLoginAndAnswer();
        $answer = $this->challengeAnswer('0123456789abcdef0123456789abcdef');

        $this->assertFalse($this->bootstrapsModules($answer, $session, pageHandlesLogin: true));
    }

    private function bootstrapsModules(
        Request $request,
        Session $session,
        bool $ignoreAuth = false,
        bool $pageHandlesLogin = false,
    ): bool {
        return PreAuthModuleGate::bootstrapsModules(
            $request,
            $session,
            new OEGlobalsBag([]),
            $ignoreAuth,
            $pageHandlesLogin,
            new FrozenClock(new \DateTimeImmutable('@1000')),
        );
    }

    /**
     * @return array{Session, Request}
     */
    private function heldLoginAndAnswer(): array
    {
        $session = $this->session();
        $session->set('authUser', 'admin');
        $session->set('authPass', '$2y$10$abcdefghijklmnopqrstuv');
        $session->set('authUserID', '7');
        $session->set('authProvider', 'Default');
        $session->set('userauthorized', '1');
        $held = PendingMfaLogin::hold($session, '', FirstFactor::Password, new FrozenClock(new \DateTimeImmutable('@1000')));
        return [$session, $this->challengeAnswer($held->challengeId)];
    }

    private function challengeAnswer(string $challengeId): Request
    {
        return Request::create(self::LOGIN_URL, 'POST', [
            'new_login_session_management' => '1',
            'form_response' => '123456',
            PendingMfaLogin::CHALLENGE_ID_FIELD => $challengeId,
        ]);
    }

    private function session(): Session
    {
        return new Session(new MockArraySessionStorage());
    }
}
