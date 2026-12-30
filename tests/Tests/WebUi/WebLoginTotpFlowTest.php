<?php

/**
 * Web-login TOTP MFA flow.
 *
 * Locks in two properties of `interface/main/main_screen.php`:
 *
 *   1. A user with TOTP enrolled who submits the correct 6-digit code
 *      completes the login (302 back to the authenticated landing page).
 *   2. Submitting the same TOTP code twice within its 90-second
 *      acceptance window rejects the second attempt (replay protection).
 *
 * Both properties depend on main_screen.php delegating TOTP verification
 * to `MfaUtils::checkTOTP` rather than inlining its own copy of the
 * verifier (as it did historically for 8 years). A regression that
 * reverted to the inline verifier — or accidentally removed the
 * delegation call — would fail #1 (login broken) or #2 (replay-window
 * silently permissive) before this file existed.
 *
 * MfaUtils has unit-level replay coverage; that test proves the helper
 * behaves correctly in isolation but does NOT prove main_screen.php
 * actually calls it. This test proves the wire-up end-to-end by driving
 * the actual /interface/main/main_screen.php login form over HTTP the
 * same way a real browser would.
 *
 * Per the webui suite's HTTP-only convention (see
 * tests/Tests/WebUi/README.md), MFA enrollment happens by driving the
 * mfa_totp.php admin UI form flow — not by direct QueryUtils INSERT.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RobThree\Auth\Providers\Qr\BaconQrCodeProvider;
use RobThree\Auth\TwoFactorAuth;
use Symfony\Component\DomCrawler\Crawler;

final class WebLoginTotpFlowTest extends TestCase
{
    private string $baseUrl;
    /** Admin session used for the mfa_totp.php enrollment + tearDown deletion. */
    private ?Client $adminHttp = null;
    /** @var list<string> ip_tracking ids a test blocked, for tearDown to unblock. */
    private array $blockedIpIds = [];
    /** Whether a test locked admin out, for tearDown to clear its failed-login counters. */
    private bool $resetsAdminLoginCounters = false;
    private const FORCE_MFA = 'Require Multi-Factor Authentication for All Users';
    private const GOOGLE_SIGNIN = 'Enable Google Sign-In';
    private const GOOGLE_CLIENT_ID = 'Google Sign-In Client ID';
    /** Admin session that changed globals, for tearDown to put them back. */
    private ?Client $globalsAdmin = null;
    /** @var array<string, bool|string> each changed global's value before the test, by label */
    private array $globalsToRestore = [];

    protected function setUp(): void
    {
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';

        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $probe = $this->buildHttp()->get($this->baseUrl . '/');
        if ($probe->getHeaderLine('Server') === '') {
            $message = 'Web login requires a real webserver (Apache/nginx) that serves session cookies with Secure';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
    }

    protected function tearDown(): void
    {
        try {
            if ($this->globalsAdmin instanceof Client && $this->globalsToRestore !== []) {
                $this->saveGlobals($this->globalsAdmin, $this->globalsToRestore);
            }
        } finally {
            $this->cleanUpAdmin();
        }
    }

    private function cleanUpAdmin(): void
    {
        $admin = $this->adminHttp;
        if ($admin instanceof Client) {
            try {
                $this->setIpsBlocked($admin, $this->blockedIpIds, false);
                if ($this->resetsAdminLoginCounters) {
                    $this->resetAdminLoginCounters($admin);
                }
            } finally {
                $this->deleteAdminTotpEnrollment($admin);
            }
        }
    }

    #[Test]
    public function testWebLoginWithValidTotpCompletesLogin(): void
    {
        $secret = $this->enrollAdminTotp();

        // Fresh HTTP client (no admin session cookies) — mimics a user
        // logging in from scratch after enrollment.
        $http = $this->buildHttp(allowRedirects: false);

        // Step 1: POST username + password. With TOTP enrolled the server
        // renders the TOTP challenge form (200), not the 302 redirect
        // that a MFA-free login would return.
        $formResp = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $this->assertSame(
            200,
            $formResp->getStatusCode(),
            'Login POST with TOTP enrolled should render the TOTP challenge form (200), not 302'
        );
        $crawler = new Crawler((string) $formResp->getBody());
        $this->assertGreaterThan(
            0,
            $crawler->filterXPath('//input[@name="totp"]')->count(),
            'TOTP challenge form should contain an input named "totp" — its absence means the MFA form did not render'
        );

        // Step 2: submit a valid TOTP computed from the enrolled secret.
        $tfa = new TwoFactorAuth(new BaconQrCodeProvider(4, '#ffffff', '#000000', 'svg'));
        $validCode = $tfa->getCode($secret);
        $totpResp = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
                'totp' => $validCode,
                'form_response' => 'true',
            ],
        ]);
        $this->assertSame(
            302,
            $totpResp->getStatusCode(),
            'Login POST with a valid TOTP should return 302 (redirect to the authenticated landing page). '
                . '200 with the TOTP form re-rendered means the code was rejected — either main_screen.php '
                . 'no longer delegates to MfaUtils, or the delegation is broken.'
        );
        $location = $totpResp->getHeaderLine('Location');
        $this->assertStringContainsString(
            '/interface/main/tabs/main.php',
            $location,
            'Post-login redirect should target the authenticated landing page'
        );
        $this->assertMatchesRegularExpression(
            '/token_main=[A-Za-z0-9]+/',
            $location,
            'Post-login redirect must carry a token_main — its absence means the session was not minted'
        );
    }

    /**
     * With the force_mfa global on, a user with no second factor is held at
     * TOTP enrollment: every other page, the tab shell included, sends them
     * there. Registering a factor releases them and signs them out, so the
     * next login is challenged for it.
     */
    #[Test]
    public function testForceMfaHoldsAnUnenrolledUserAtEnrollment(): void
    {
        // Turn force_mfa on from a session that signed in before it was on.
        $settings = $this->buildHttp();
        $this->signInWithoutMfa($settings);
        $this->changeGlobals($settings, [self::FORCE_MFA => true]);

        $http = $this->buildHttp(allowRedirects: false);
        $login = $this->signInWithoutMfa($http);
        $this->assertSame(302, $login->getStatusCode(), 'Login without a factor should redirect');
        $this->assertStringContainsString(
            '/interface/usergroup/mfa_totp.php?action=reg1',
            $login->getHeaderLine('Location'),
            'With force_mfa on, a user with no factor should be sent to enrollment, not the tab shell'
        );

        foreach (['/interface/main/tabs/main.php', '/interface/main/finder/dynamic_finder.php'] as $page) {
            $resp = $http->get($this->baseUrl . $page);
            $this->assertSame(302, $resp->getStatusCode(), "{$page} should refuse a user held at enrollment");
            $this->assertStringContainsString(
                '/interface/usergroup/mfa_totp.php?action=reg1',
                $resp->getHeaderLine('Location'),
                "{$page} should send a user held at enrollment back to enrollment"
            );
        }

        // A code that does not come from the new key saves nothing: a key the
        // user never scanned would lock them out at the next login.
        [$secret, $reg2Body] = $this->openTotpRegistration($http);
        $wrong = $this->postRegistration($http, $reg2Body, $this->currentCode($secret) === '000000' ? '111111' : '000000');
        $this->assertStringContainsString(
            'mfa_totp.php?action=reg1',
            (string) $wrong->getBody(),
            'A wrong code should send the user back to start registration again'
        );
        $stillHeld = $http->get($this->baseUrl . '/interface/main/finder/dynamic_finder.php');
        $this->assertStringContainsString(
            '/interface/usergroup/mfa_totp.php?action=reg1',
            $stillHeld->getHeaderLine('Location'),
            'A wrong code should leave the user held at enrollment'
        );

        [$secret, $reg2Body] = $this->openTotpRegistration($http);
        // From here admin may have a factor: tearDown removes it.
        $this->adminHttp = $settings;
        $reg3 = $this->postRegistration($http, $reg2Body, $this->currentCode($secret));
        // js_escape() writes the URL with escaped slashes.
        $this->assertStringContainsString(
            'logout.php',
            (string) $reg3->getBody(),
            'Registering while held should send the user to sign in again with the new factor'
        );

        // The session is closed on the server too, not only by the page's script.
        $after = $http->get($this->baseUrl . '/interface/main/finder/dynamic_finder.php?site=default');
        $this->assertStringContainsString(
            'login_screen.php',
            (string) $after->getBody(),
            'Registering while held should end the session'
        );
    }

    /**
     * A held session whose user registers a factor from another session is
     * done: it is signed out at enrollment instead of being shown the key.
     */
    #[Test]
    public function testForceMfaSignsOutAHeldSessionOnceAFactorExists(): void
    {
        $settings = $this->buildHttp();
        $this->signInWithoutMfa($settings);
        $this->changeGlobals($settings, [self::FORCE_MFA => true]);

        $held = $this->buildHttp(allowRedirects: false);
        $this->signInWithoutMfa($held);

        // The settings session signed in before force_mfa was on, so it is not
        // held and registers normally.
        [$secret, $reg2Body] = $this->openTotpRegistration($settings);
        $this->adminHttp = $settings;
        $this->postRegistration($settings, $reg2Body, $this->currentCode($secret));

        $resp = $held->get($this->baseUrl . '/interface/usergroup/mfa_totp.php?action=reg1');
        $this->assertSame(302, $resp->getStatusCode(), 'A held session should be sent away once the user has a factor');
        $this->assertStringContainsString('login_screen.php', $resp->getHeaderLine('Location'));
        $this->assertStringContainsString(
            'login_screen.php',
            (string) $held->get($this->baseUrl . '/interface/main/finder/dynamic_finder.php?site=default')->getBody(),
            'The held session should be closed'
        );
    }

    /**
     * A held session that posts to main_screen.php after the user registered a
     * factor from another session is signed out, not let into the app without
     * answering that factor.
     */
    #[Test]
    public function testForceMfaHeldSessionCannotEnterMainScreenOnceAFactorExists(): void
    {
        $settings = $this->buildHttp();
        $this->signInWithoutMfa($settings);
        $this->changeGlobals($settings, [self::FORCE_MFA => true]);

        $held = $this->buildHttp(allowRedirects: false);
        $this->signInWithoutMfa($held);
        $reg1 = (string) $held->get($this->baseUrl . '/interface/usergroup/mfa_totp.php?action=reg1')->getBody();
        $heldToken = $this->extractCsrfToken($reg1, 'held reg1');

        [$secret, $reg2Body] = $this->openTotpRegistration($settings);
        $this->adminHttp = $settings;
        $this->postRegistration($settings, $reg2Body, $this->currentCode($secret));

        $resp = $held->post($this->baseUrl . '/interface/main/main_screen.php?site=default', [
            'form_params' => ['csrf_token_form' => $heldToken],
        ]);
        $this->assertStringNotContainsString(
            'tabs/main.php',
            $resp->getHeaderLine('Location'),
            'A held session must not be sent to the tab shell'
        );
        $this->assertStringContainsString(
            'login_screen.php',
            $resp->getHeaderLine('Location'),
            'A held session should get the login screen once the user has a factor'
        );
        $this->assertStringContainsString(
            'login_screen.php',
            (string) $held->get($this->baseUrl . '/interface/main/finder/dynamic_finder.php?site=default')->getBody(),
            'The held session should be closed'
        );
    }

    /**
     * A held session whose user has registered a factor elsewhere can sign in
     * again in the same browser: the new sign-in ends the old hold, so passing
     * the TOTP challenge opens the app.
     */
    #[Test]
    public function testForceMfaHeldSessionSignsInAgainWithItsNewFactor(): void
    {
        $settings = $this->buildHttp();
        $this->signInWithoutMfa($settings);
        $this->changeGlobals($settings, [self::FORCE_MFA => true]);

        $held = $this->buildHttp(allowRedirects: false);
        $this->signInWithoutMfa($held);

        [$secret, $reg2Body] = $this->openTotpRegistration($settings);
        $this->adminHttp = $settings;
        $this->postRegistration($settings, $reg2Body, $this->currentCode($secret));

        $challenge = $this->postFirstFactor($held);
        $resp = $held->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => '',
                'clearPass' => '',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
                'totp' => $this->currentCode($secret),
                'form_response' => 'true',
                'mfa_challenge_id' => $this->challengeId($challenge),
            ],
        ]);
        $this->assertSame(302, $resp->getStatusCode(), 'A valid TOTP answer should complete the new sign-in');
        $this->assertStringContainsString(
            '/interface/main/tabs/main.php',
            $resp->getHeaderLine('Location'),
            'A held session that signs in again with its new factor should reach the tab shell'
        );
    }

    /**
     * Only a verified Google sign-in skips the password step at enrollment. A
     * password-held session that posts Google sign-in fields to main_screen.php
     * without signing in is signed out, never held as a Google sign-in, even
     * when it also posts the login form's new_login_session_management field.
     */
    #[Test]
    public function testForceMfaHeldPasswordSessionCannotClaimGoogleSignIn(): void
    {
        $settings = $this->buildHttp();
        $this->signInWithoutMfa($settings);
        $this->changeGlobals($settings, [
            self::FORCE_MFA => true,
            self::GOOGLE_SIGNIN => true,
            self::GOOGLE_CLIENT_ID => 'force-mfa-test.apps.googleusercontent.com',
        ]);

        foreach (['without the login field' => [], 'with the login field' => ['new_login_session_management' => '1']] as $case => $loginField) {
            $held = $this->buildHttp(allowRedirects: false);
            $login = $this->signInWithoutMfa($held);
            $this->assertStringContainsString('mfa_totp.php?action=reg1', $login->getHeaderLine('Location'));
            $reg1 = (string) $held->get($this->baseUrl . '/interface/usergroup/mfa_totp.php?action=reg1')->getBody();

            // Google sign-in fields with no token check behind them, on a
            // main_screen.php request with no auth=login. A hold starts only
            // in the request whose login verified a first factor, so this
            // request signs the session out rather than holding it anew.
            $post = $held->post($this->baseUrl . '/interface/main/main_screen.php?site=default', [
                'form_params' => [
                    'csrf_token_form' => $this->extractCsrfToken($reg1, "held reg1 {$case}"),
                    'used_google_signin' => '1',
                    'google_signin_token' => 'not-a-google-token',
                ] + $loginField,
            ]);
            $this->assertSame(302, $post->getStatusCode(), "The request should redirect ({$case})");
            $this->assertStringContainsString(
                'login_screen.php',
                $post->getHeaderLine('Location'),
                "A session that needs enrollment outside a sign-in should be sent to sign in again ({$case})"
            );
            $this->assertStringContainsString(
                'login_screen.php',
                (string) $held->get($this->baseUrl . '/interface/main/finder/dynamic_finder.php?site=default')->getBody(),
                "The session should be closed, not held at enrollment without its password ({$case})"
            );
        }
    }

    /**
     * Open TOTP registration (reg1, then reg2 with the password) and return
     * the new key's secret and the reg2 page.
     *
     * @return array{0: string, 1: string}
     */
    private function openTotpRegistration(Client $http): array
    {
        $reg1 = $http->get($this->baseUrl . '/interface/usergroup/mfa_totp.php?action=reg1');
        $this->assertSame(200, $reg1->getStatusCode(), 'The enrollment page should open');
        $reg2 = $http->post($this->baseUrl . '/interface/usergroup/mfa_totp.php', [
            'form_params' => [
                'csrf_token_form' => $this->extractCsrfToken((string) $reg1->getBody(), 'reg1'),
                'action' => 'reg2',
                'clearPass' => 'pass',
                'error' => '',
            ],
        ]);
        $body = (string) $reg2->getBody();
        return [$this->extractPlainSecret($body), $body];
    }

    private function postRegistration(Client $http, string $reg2Body, string $code): \Psr\Http\Message\ResponseInterface
    {
        return $http->post($this->baseUrl . '/interface/usergroup/mfa_totp.php', [
            'form_params' => [
                'csrf_token_form' => $this->extractCsrfToken($reg2Body, 'reg2'),
                'action' => 'reg3',
                'error' => '',
                'totp_code' => $code,
            ],
        ]);
    }

    private function currentCode(string $secret): string
    {
        return (new TwoFactorAuth(new BaconQrCodeProvider(4, '#ffffff', '#000000', 'svg')))->getCode($secret);
    }

    /**
     * A user who signed in with Google has no password, so the browser
     * answers the challenge with empty username and password fields and
     * nothing that proves the first factor. The server has to remember
     * that the first factor passed instead of authenticating again.
     */
    #[Test]
    public function testTotpChallengeCompletesWithoutResendingFirstFactor(): void
    {
        $secret = $this->enrollAdminTotp();
        $http = $this->buildHttp(allowRedirects: false);

        $formResp = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $this->assertSame(200, $formResp->getStatusCode(), 'Login POST should render the TOTP challenge form');
        $crawler = new Crawler((string) $formResp->getBody());
        $this->assertGreaterThan(
            0,
            $crawler->filterXPath('//input[@name="totp"]')->count(),
            'TOTP challenge form should contain an input named "totp"'
        );

        $tfa = new TwoFactorAuth(new BaconQrCodeProvider(4, '#ffffff', '#000000', 'svg'));
        $totpResp = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => '',
                'clearPass' => '',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
                'totp' => $tfa->getCode($secret),
                'form_response' => 'true',
                'mfa_challenge_id' => $this->challengeId($crawler),
            ],
        ]);
        $this->assertSame(
            302,
            $totpResp->getStatusCode(),
            'A valid TOTP answer should complete the login without the first factor being sent again'
        );
        $location = $totpResp->getHeaderLine('Location');
        $this->assertStringContainsString('/interface/main/tabs/main.php', $location);
        $this->assertMatchesRegularExpression('/token_main=[A-Za-z0-9]+/', $location);
        $this->assertCount(
            0,
            $crawler->filterXPath('//input[@name="clearPass"]'),
            'The challenge form must not echo the password back to the browser'
        );
    }

    /**
     * A wrong code re-renders the challenge and keeps the first factor
     * held, so the next answer needs only the code.
     */
    #[Test]
    public function testTotpChallengeAcceptsAnotherAnswerAfterAWrongOne(): void
    {
        $secret = $this->enrollAdminTotp();
        $http = $this->buildHttp(allowRedirects: false);
        $url = $this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default';

        $challengeId = $this->challengeId($this->postFirstFactor($http));
        $tfa = new TwoFactorAuth(new BaconQrCodeProvider(4, '#ffffff', '#000000', 'svg'));
        $validCode = $tfa->getCode($secret);
        $wrongCode = $validCode === '000000' ? '000001' : '000000';

        $wrongResp = $http->post($url, [
            'form_params' => [
                'new_login_session_management' => '1',
                'totp' => $wrongCode,
                'form_response' => 'true',
                'mfa_challenge_id' => $challengeId,
            ],
        ]);
        $this->assertSame(200, $wrongResp->getStatusCode(), 'A wrong code should re-render the challenge');
        $wrongForm = new Crawler((string) $wrongResp->getBody());
        $this->assertGreaterThan(
            0,
            $wrongForm->filterXPath('//input[@name="totp"]')->count(),
            'A wrong code should re-render the TOTP challenge form'
        );
        $this->assertSame($challengeId, $this->challengeId($wrongForm), 'A wrong code should keep the same challenge open');

        $rightResp = $http->post($url, [
            'form_params' => [
                'new_login_session_management' => '1',
                'totp' => $validCode,
                'form_response' => 'true',
                'mfa_challenge_id' => $challengeId,
            ],
        ]);
        $this->assertSame(302, $rightResp->getStatusCode(), 'The right code should then complete the login');
        $this->assertStringContainsString('/interface/main/tabs/main.php', $rightResp->getHeaderLine('Location'));
    }

    /**
     * A post that carries a first factor starts a new login, even while
     * an earlier one is held for its second factor.
     */
    #[Test]
    public function testFirstFactorPostDuringHeldLoginStartsANewLogin(): void
    {
        $secret = $this->enrollAdminTotp();
        $http = $this->buildHttp(allowRedirects: false);
        $url = $this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default';

        $http->post($url, [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $tfa = new TwoFactorAuth(new BaconQrCodeProvider(4, '#ffffff', '#000000', 'svg'));
        $resp = $http->post($url, [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'wrong-password',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
                'totp' => $tfa->getCode($secret),
                'form_response' => 'true',
            ],
        ]);
        $this->assertNotSame(302, $resp->getStatusCode(), 'A wrong password must not complete the held login');
        $this->assertStringContainsString(
            'login_screen',
            (string) $resp->getBody(),
            'A wrong password should send the browser back to the login screen'
        );
    }

    /**
     * Resuming a held login refuses a blocked IP address, as the password
     * check does.
     */
    #[Test]
    public function testBlockedIpCannotResumeAHeldLogin(): void
    {
        $secret = $this->enrollAdminTotp();
        $http = $this->buildHttp(allowRedirects: false);
        $url = $this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default';

        $challengeId = $this->challengeId($this->postFirstFactor($http));

        // Block every tracked address that is not blocked yet. The test
        // client's address is among them, since the login above recorded it.
        $admin = $this->adminHttp;
        self::assertInstanceOf(Client::class, $admin);
        $this->blockedIpIds = $this->unblockedTrackedIpIds($admin);
        $this->assertNotSame([], $this->blockedIpIds, 'The login should have recorded the client address');
        $this->setIpsBlocked($admin, $this->blockedIpIds, true);
        $failsBefore = $this->ipFailCount($admin, $this->blockedIpIds);

        $tfa = new TwoFactorAuth(new BaconQrCodeProvider(4, '#ffffff', '#000000', 'svg'));
        $resp = $http->post($url, [
            'form_params' => [
                'new_login_session_management' => '1',
                'totp' => $tfa->getCode($secret),
                'form_response' => 'true',
                'mfa_challenge_id' => $challengeId,
            ],
        ]);
        $this->assertNotSame(302, $resp->getStatusCode(), 'A blocked address must not complete the held login');
        $this->assertStringContainsString('login_screen', (string) $resp->getBody());
        $this->assertSame(
            $failsBefore + 1,
            $this->ipFailCount($admin, $this->blockedIpIds),
            'The refused answer should count as a failed login from the blocked address'
        );
    }

    /**
     * A first factor that passed must not leave the session signed in
     * before the second factor does.
     */
    #[Test]
    public function testSessionIsNotSignedInWhileChallengeIsPending(): void
    {
        $secret = $this->enrollAdminTotp();
        $http = $this->buildHttp(allowRedirects: false);
        $challengeId = $this->challengeId($this->postFirstFactor($http));

        $pageResp = $http->get($this->baseUrl . '/interface/main/about_page.php?site=default');
        $this->assertStringContainsString(
            'login_screen',
            (string) $pageResp->getBody(),
            'A page other than the challenge must send a pending session back to the login screen'
        );

        // Only main_screen.php resumes a held login. Another page that gets
        // a challenge answer still treats the session as signed out.
        $tfa = new TwoFactorAuth(new BaconQrCodeProvider(4, '#ffffff', '#000000', 'svg'));
        $answer = [
            'new_login_session_management' => '1',
            'totp' => $tfa->getCode($secret),
            'form_response' => 'true',
            'mfa_challenge_id' => $challengeId,
        ];
        $answerResp = $http->post($this->baseUrl . '/interface/main/about_page.php?auth=login&site=default', [
            'form_params' => $answer,
        ]);
        $this->assertStringContainsString(
            'login_screen',
            (string) $answerResp->getBody(),
            'A challenge answer posted to another page must not resume the held login'
        );

        // Neither refusal cancels the open challenge. A stale tab or a
        // polling frame on the same session must not sign the user out of it.
        $rightResp = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => $answer,
        ]);
        $this->assertSame(302, $rightResp->getStatusCode(), 'The challenge should still complete after other requests');
        $this->assertStringContainsString('/interface/main/tabs/main.php', $rightResp->getHeaderLine('Location'));
    }

    /**
     * Only main_screen.php takes a first factor. A password posted to any
     * other page with auth=login must not sign that request in, or the page
     * would run without the second-factor challenge (and without the
     * force_mfa enrollment hold).
     */
    #[Test]
    public function testLoginPostToAnotherPageIsNotSignedIn(): void
    {
        $this->enrollAdminTotp();
        $http = $this->buildHttp(allowRedirects: false);
        $resp = $http->post($this->baseUrl . '/interface/main/about_page.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $body = (string) $resp->getBody();
        $this->assertStringContainsString('login_screen', $body, 'A login posted to another page should get the login screen');
        $this->assertStringNotContainsString('About OpenEMR', $body, 'A login posted to another page must not render it');
    }

    /**
     * A new first factor replaces the held login, so an answer from the
     * earlier challenge page must not be checked against the new one.
     */
    #[Test]
    public function testAnAnswerToAnEarlierChallengeIsRefused(): void
    {
        $secret = $this->enrollAdminTotp();
        $http = $this->buildHttp(allowRedirects: false);
        $url = $this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default';
        $earlierId = $this->challengeId($this->postFirstFactor($http));
        $laterId = $this->challengeId($this->postFirstFactor($http));
        $this->assertNotSame($earlierId, $laterId, 'Each first factor should open a new challenge');

        $tfa = new TwoFactorAuth(new BaconQrCodeProvider(4, '#ffffff', '#000000', 'svg'));
        $answer = [
            'new_login_session_management' => '1',
            'totp' => $tfa->getCode($secret),
            'form_response' => 'true',
        ];
        $staleResp = $http->post($url, ['form_params' => $answer + ['mfa_challenge_id' => $earlierId]]);
        $this->assertNotSame(302, $staleResp->getStatusCode(), 'An answer to an earlier challenge must not complete the login');
        $this->assertStringContainsString('login_screen', (string) $staleResp->getBody());

        // The stale answer never reached the code check, so the same code
        // still completes the open challenge.
        $rightResp = $http->post($url, ['form_params' => $answer + ['mfa_challenge_id' => $laterId]]);
        $this->assertSame(302, $rightResp->getStatusCode(), 'The open challenge should still complete');
    }

    /**
     * Resuming a held password login refuses an account locked by failed
     * logins while the challenge was open, as the password check does.
     */
    #[Test]
    public function testLockedAccountCannotResumeAHeldLogin(): void
    {
        $secret = $this->enrollAdminTotp();
        $http = $this->buildHttp(allowRedirects: false);
        $url = $this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default';
        $challengeId = $this->challengeId($this->postFirstFactor($http));

        // Lock the account from another browser. The default limit is 20.
        $this->resetsAdminLoginCounters = true;
        $other = $this->buildHttp(allowRedirects: false);
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $other->post($url, [
                'form_params' => [
                    'authUser' => 'admin',
                    'clearPass' => 'wrong-password',
                    'languageChoice' => '1',
                    'new_login_session_management' => '1',
                ],
            ]);
        }

        $tfa = new TwoFactorAuth(new BaconQrCodeProvider(4, '#ffffff', '#000000', 'svg'));
        $resp = $http->post($url, [
            'form_params' => [
                'new_login_session_management' => '1',
                'totp' => $tfa->getCode($secret),
                'form_response' => 'true',
                'mfa_challenge_id' => $challengeId,
            ],
        ]);
        $this->assertNotSame(302, $resp->getStatusCode(), 'A locked account must not complete the held login');
        $this->assertStringContainsString('login_screen', (string) $resp->getBody());
    }

    /**
     * Array values for fields read as strings send the browser back to the
     * login screen rather than failing the request.
     */
    #[Test]
    public function testArrayFieldsReturnTheLoginScreen(): void
    {
        $this->enrollAdminTotp();
        $http = $this->buildHttp(allowRedirects: false);
        $url = $this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default';

        $passwordResp = $http->post($url, [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => ['pass'],
                'new_login_session_management' => '1',
            ],
        ]);
        $this->assertSame(200, $passwordResp->getStatusCode(), 'An array password must not fail the request');
        $this->assertStringContainsString('login_screen', (string) $passwordResp->getBody());

        $challengeId = $this->challengeId($this->postFirstFactor($http));
        $answerResp = $http->post($url, [
            'form_params' => [
                'new_login_session_management' => '1',
                'totp' => ['000000'],
                'form_response' => ['true'],
                'mfa_challenge_id' => $challengeId,
            ],
        ]);
        $this->assertSame(200, $answerResp->getStatusCode(), 'An array answer must not fail the request');
        $this->assertStringContainsString('login_screen', (string) $answerResp->getBody());
    }

    #[Test]
    public function testWebLoginRejectsReplayedTotpWithinAcceptanceWindow(): void
    {
        $secret = $this->enrollAdminTotp();

        $tfa = new TwoFactorAuth(new BaconQrCodeProvider(4, '#ffffff', '#000000', 'svg'));
        $code = $tfa->getCode($secret);

        // First login consumes the valid code.
        $http1 = $this->buildHttp(allowRedirects: false);
        $r1 = $http1->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
                'totp' => $code,
                'form_response' => 'true',
            ],
        ]);
        $this->assertSame(
            302,
            $r1->getStatusCode(),
            'First TOTP submission with a valid code should succeed (302). '
                . 'If this is not 302, the enrollment did not take effect.'
        );

        // Second login attempt with the SAME code from a fresh session.
        // The replay-protection state recorded by the first login must
        // reject this one — even though RobThree would still verify
        // the code as valid within its 90s acceptance window.
        $http2 = $this->buildHttp(allowRedirects: false);
        $r2 = $http2->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
                'totp' => $code,
                'form_response' => 'true',
            ],
        ]);
        $this->assertSame(
            200,
            $r2->getStatusCode(),
            'Replaying the exact same TOTP code within its 90s acceptance window '
                . 'must be rejected (server re-renders the TOTP form, HTTP 200 — not 302). '
                . '302 here means main_screen.php is not going through MfaUtils::checkTOTP '
                . '(no replay protection) or the delegation is broken.'
        );
        $crawler = new Crawler((string) $r2->getBody());
        $this->assertGreaterThan(
            0,
            $crawler->filterXPath('//input[@name="totp"]')->count(),
            'On replay rejection the server should re-render the TOTP challenge form'
        );
    }

    /**
     * Drive mfa_totp.php's reg1 -> reg2 -> reg3 enrollment flow as admin
     * over HTTP and return the base32 secret the server generated.
     * $this->adminHttp holds the enrollment session for tearDown to
     * delete the registration after each test.
     */
    private function enrollAdminTotp(): string
    {
        $admin = $this->buildHttp();
        // Log in as admin via the standard main_screen.php login (no MFA
        // yet — we're the ones about to enroll it).
        $loginResp = $admin->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        // Defensive guard: if admin already has TOTP enrolled (shared
        // test env leftover, prior interrupted test run, or a real
        // pre-existing enrollment), the login lands on the TOTP
        // challenge form — the enrollment flow below would either
        // fail confusingly or delete the pre-existing registration in
        // tearDown. Skip is the right answer for local dev
        // environments where a developer may have real TOTP enrolled.
        // But in CI a silent skip would let the whole webui suite
        // green-pass without actually exercising the valid-login and
        // replay assertions this file exists to lock in — a real
        // regression that stopped issuing TOTP challenges could ride
        // in unnoticed. Hard-fail on CI so the ambiguity surfaces.
        // Bail before assigning $this->adminHttp so tearDown does
        // nothing in the skip case.
        if (
            $loginResp->getStatusCode() === 200
            && (new Crawler((string) $loginResp->getBody()))
                ->filterXPath('//input[@name="totp"]')
                ->count() > 0
        ) {
            $message = 'Shared admin already has TOTP enrolled — skipping to avoid clobbering pre-existing registration';
            if (getenv('CI') !== false) {
                self::fail(
                    $message
                    . '. In CI this is a hard failure — a clean runner should not have TOTP pre-enrolled for admin. '
                    . 'If a CI job is intentionally sharing a stateful env, use a dedicated non-admin CI account for '
                    . 'the enrollment flow instead of clearing admin state each run.'
                );
            }
            $this->markTestSkipped($message);
        }

        // Step reg1: fetch the password-prompt form to grab a CSRF token.
        $reg1 = $admin->get($this->baseUrl . '/interface/usergroup/mfa_totp.php?action=reg1');
        $this->assertSame(200, $reg1->getStatusCode(), 'GET mfa_totp.php?action=reg1 should render');
        $reg1Csrf = $this->extractCsrfToken((string) $reg1->getBody(), 'mfa_totp.php reg1');

        // Step reg2: POST password + action=reg2 → server generates the
        // secret + renders the QR / plain-text secret display, stashes
        // the secret in the session.
        $reg2 = $admin->post($this->baseUrl . '/interface/usergroup/mfa_totp.php', [
            'form_params' => [
                'csrf_token_form' => $reg1Csrf,
                'action' => 'reg2',
                'clearPass' => 'pass',
                'error' => '',
            ],
        ]);
        $this->assertSame(200, $reg2->getStatusCode(), 'POST mfa_totp.php reg2 should render the secret page');
        $reg2Body = (string) $reg2->getBody();
        $secret = $this->extractPlainSecret($reg2Body);

        // Step reg3: POST action=reg3 with a code from the new key → server
        // pulls totpSecret from the session (stashed during reg2), checks the
        // code against it and INSERTs into login_mfa_registrations.
        $reg2Csrf = $this->extractCsrfToken($reg2Body, 'mfa_totp.php reg2');
        $admin->post($this->baseUrl . '/interface/usergroup/mfa_totp.php', [
            'form_params' => [
                'csrf_token_form' => $reg2Csrf,
                'action' => 'reg3',
                'error' => '',
                'totp_code' => $this->currentCode($secret),
            ],
        ]);

        $this->adminHttp = $admin;
        return $secret;
    }

    /**
     * Post admin's password, which opens the TOTP challenge, and return the
     * challenge form.
     */
    private function postFirstFactor(Client $http): Crawler
    {
        $resp = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $this->assertSame(200, $resp->getStatusCode(), 'Login POST should render the TOTP challenge form');
        $form = new Crawler((string) $resp->getBody());
        $this->assertGreaterThan(0, $form->filterXPath('//input[@name="totp"]')->count(), 'Login POST should render the TOTP challenge form');
        return $form;
    }

    /** Sign admin in on a site where admin has no second factor. */
    private function signInWithoutMfa(Client $http): \Psr\Http\Message\ResponseInterface
    {
        $resp = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $this->assertCount(
            0,
            (new Crawler((string) $resp->getBody()))->filterXPath('//input[@name="totp"]'),
            'admin should have no second factor before this test'
        );
        return $resp;
    }

    /**
     * Change globals for this test; tearDown puts back the values they had.
     *
     * @param array<string, bool|string> $values new values by the label on the Globals page
     */
    private function changeGlobals(Client $admin, array $values): void
    {
        $this->globalsAdmin = $admin;
        foreach ($this->saveGlobals($admin, $values) as $label => $before) {
            if (!array_key_exists($label, $this->globalsToRestore)) {
                $this->globalsToRestore[$label] = $before;
            }
        }
    }

    /**
     * Set globals through the Globals page, by the label each row shows. The
     * whole form is posted back as loaded, as a browser would: the page saves
     * every global it is sent, so a partial post would clear the others.
     *
     * @param array<string, bool|string> $values a checkbox takes a bool, a text field a string
     * @return array<string, bool|string> the values they had before
     */
    private function saveGlobals(Client $admin, array $values): array
    {
        $url = $this->baseUrl . '/interface/super/edit_globals.php';
        $page = new Crawler((string) $admin->get($url)->getBody(), $url);
        $form = $page->filterXPath('//button[@name="form_save"]')->first()->form();
        $before = [];
        foreach ($values as $label => $value) {
            $input = $page->filterXPath(
                '//div[contains(@class, "form-group")][div[normalize-space(.) = "' . $label . '"]]//input'
            )->first();
            self::assertCount(1, $input, "The Globals page should show {$label}");
            $name = $input->attr('name');
            self::assertIsString($name);
            $field = $form[$name];
            if (is_bool($value)) {
                self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\ChoiceFormField::class, $field);
                $before[$label] = $field->hasValue();
                if ($value) {
                    $field->tick();
                } else {
                    $field->untick();
                }
            } else {
                self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\InputFormField::class, $field);
                $current = $field->getValue();
                self::assertIsString($current);
                $before[$label] = $current;
                $field->setValue($value);
            }
        }
        $saved = $admin->post($form->getUri(), ['form_params' => $form->getPhpValues()]);
        self::assertSame(200, $saved->getStatusCode(), 'Saving the Globals page should succeed');
        return $before;
    }

    /** The challenge id a challenge form echoes back with its answer. */
    private function challengeId(Crawler $form): string
    {
        $field = $form->filterXPath('//input[@name="mfa_challenge_id"]');
        self::assertCount(1, $field, 'The challenge form should name the challenge it answers');
        $id = $field->attr('value');
        self::assertIsString($id);
        self::assertNotSame('', $id, 'The challenge form should carry a challenge id');
        return $id;
    }

    /**
     * Clear admin's failed-login counter and every tracked address's
     * counter, through the endpoint the admin pages post to.
     */
    private function resetAdminLoginCounters(Client $admin): void
    {
        $token = $this->counterToken($admin);
        $admin->post($this->baseUrl . '/library/ajax/login_counter_ip_tracker.php', [
            'form_params' => ['function' => 'resetUsernameCounter', 'username' => 'admin', 'csrf_token_form' => $token],
        ]);
        foreach ($this->unblockedTrackedIpIds($admin) as $ipId) {
            $admin->post($this->baseUrl . '/library/ajax/login_counter_ip_tracker.php', [
                'form_params' => ['function' => 'resetIpCounter', 'ipId' => $ipId, 'csrf_token_form' => $token],
            ]);
        }
    }

    /**
     * Delete the TOTP registration this test installed. tearDown safety
     * net so admin state doesn't leak across tests + suites.
     */
    private function deleteAdminTotpEnrollment(Client $admin): void
    {
        $listResp = $admin->get($this->baseUrl . '/interface/usergroup/mfa_registrations.php');
        if ($listResp->getStatusCode() !== 200) {
            return;
        }
        $listBody = (string) $listResp->getBody();
        // If the session expired we cannot cleanly delete; skip and let
        // the container tear-down handle it.
        if (!preg_match('/csrf_token_form"\s+value="([a-f0-9]+)"/', $listBody, $matches)) {
            return;
        }
        $admin->post($this->baseUrl . '/interface/usergroup/mfa_registrations.php', [
            'form_params' => [
                'csrf_token_form' => $matches[1],
                'form_delete_method' => 'TOTP',
                'form_delete_name' => 'App Based 2FA',
                // Removing a factor takes the current password.
                'clearPass' => 'pass',
            ],
        ]);
    }

    /**
     * Read the IP Tracker report as admin and return the ids of addresses
     * that are not manually blocked.
     *
     * @return list<string>
     */
    private function unblockedTrackedIpIds(Client $admin): array
    {
        $ids = [];
        $boxes = $this->ipTrackerReport($admin)->filterXPath('//input[starts-with(@id, "manual-block-")]');
        foreach ($boxes as $box) {
            if (!$box instanceof \DOMElement || $box->hasAttribute('checked')) {
                continue;
            }
            $ids[] = substr($box->getAttribute('id'), strlen('manual-block-'));
        }
        return $ids;
    }

    /**
     * Sum the failed-login counters the IP Tracker report shows for $ipIds.
     *
     * @param list<string> $ipIds
     */
    private function ipFailCount(Client $admin, array $ipIds): int
    {
        $report = $this->ipTrackerReport($admin);
        $total = 0;
        foreach ($ipIds as $ipId) {
            $cell = $report->filterXPath('//td[@id="fail-counter-' . $ipId . '"]');
            self::assertCount(1, $cell, "IP Tracker should show a failed-login counter for entry {$ipId}");
            // The cell holds the count, then a reset button when the count is not zero.
            $count = trim($cell->getNode(0)->firstChild->textContent ?? '');
            self::assertTrue(ctype_digit($count), "IP Tracker entry {$ipId} should show a numeric failed-login counter");
            $total += (int) $count;
        }
        return $total;
    }

    private function ipTrackerReport(Client $admin): Crawler
    {
        $page = $admin->get($this->baseUrl . '/interface/reports/ip_tracker.php');
        $this->assertSame(200, $page->getStatusCode(), 'GET ip_tracker.php should render');
        $report = $admin->post($this->baseUrl . '/interface/reports/ip_tracker.php', [
            'form_params' => [
                'csrf_token_form' => $this->extractCsrfToken((string) $page->getBody(), 'ip_tracker.php'),
                'form_refresh' => 'true',
            ],
        ]);
        return new Crawler((string) $report->getBody());
    }

    /**
     * Block or unblock IP Tracker entries through the endpoint its
     * checkboxes post to.
     *
     * @param list<string> $ipIds
     */
    private function setIpsBlocked(Client $admin, array $ipIds, bool $blocked): void
    {
        if ($ipIds === []) {
            return;
        }
        $token = $this->counterToken($admin);
        foreach ($ipIds as $ipId) {
            $admin->post($this->baseUrl . '/library/ajax/login_counter_ip_tracker.php', [
                'form_params' => [
                    'function' => $blocked ? 'disableIp' : 'enableIp',
                    'ipId' => $ipId,
                    'csrf_token_form' => $token,
                ],
            ]);
        }
    }

    /** The token login_counter_ip_tracker.php checks, read from the IP Tracker page. */
    private function counterToken(Client $admin): string
    {
        $page = (string) $admin->get($this->baseUrl . '/interface/reports/ip_tracker.php')->getBody();
        // The page's script sends this token with each checkbox change.
        $afterAppend = explode('request.append("csrf_token_form", "', $page, 2);
        self::assertCount(2, $afterAppend, 'ip_tracker.php should embed the token its block checkboxes send');
        $token = explode('"', $afterAppend[1], 2)[0];
        self::assertMatchesRegularExpression('/^[a-f0-9]+$/', $token, 'ip_tracker.php should embed a hex token');
        return $token;
    }

    private function extractCsrfToken(string $body, string $where): string
    {
        self::assertMatchesRegularExpression(
            '/name="csrf_token_form"\s+value="([a-f0-9]+)"/',
            $body,
            "csrf_token_form input not found on {$where}"
        );
        preg_match('/name="csrf_token_form"\s+value="([a-f0-9]+)"/', $body, $matches);
        self::assertArrayHasKey(1, $matches, "csrf_token_form regex should have captured the token on {$where}");
        return $matches[1];
    }

    /**
     * mfa_totp.php:188 renders the base32 secret as a plain-text `<p>`
     * (16-32 uppercase base32 chars) so users who can't scan the QR
     * can paste it into their authenticator app. Scrape it directly.
     */
    private function extractPlainSecret(string $body): string
    {
        self::assertMatchesRegularExpression(
            '/<p>\s*[A-Z2-7]{16,64}\s*<\/p>/',
            $body,
            'reg2 response should contain a <p> with the base32 secret. '
                . 'If this fails, the mfa_totp.php reg2 template changed shape.'
        );
        preg_match('/<p>\s*([A-Z2-7]{16,64})\s*<\/p>/', $body, $matches);
        self::assertArrayHasKey(1, $matches, 'preg_match should have captured the secret group');
        return $matches[1];
    }

    private function buildHttp(bool $allowRedirects = true): Client
    {
        return new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => $allowRedirects,
            'timeout' => 15,
        ]);
    }
}
