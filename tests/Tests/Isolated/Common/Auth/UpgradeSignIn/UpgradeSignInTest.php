<?php

/**
 * Isolated tests for UpgradeSignIn.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\UpgradeSignIn;

use OpenEMR\Common\Auth\UpgradeSignIn\SignInResult;
use OpenEMR\Common\Auth\UpgradeSignIn\UpgradeSignIn;
use OpenEMR\Common\Csrf\CsrfUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class UpgradeSignInTest extends TestCase
{
    private const RELEASE = '8.7.0/594/15';

    private FakeSignInChecks $checks;

    private Session $session;

    protected function setUp(): void
    {
        $this->checks = new FakeSignInChecks();
        $this->session = new Session(new MockArraySessionStorage());
        $this->session->start();
    }

    public function testAnAdministratorWithoutASecondFactorIsSignedIn(): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true);
        $signIn = $this->signIn();
        $oldId = $this->session->getId();
        $oldToken = $signIn->formToken($this->session);

        $result = $signIn->attempt($this->form(['username' => 'admin', 'password' => 'pass']), $this->session);

        $this->assertSame(SignInResult::SignedIn, $result);
        $this->assertTrue($signIn->isSignedIn($this->session));
        $this->assertNotSame($oldId, $this->session->getId(), 'signing in starts a new session id');
        $this->assertNotSame($oldToken, $signIn->formToken($this->session), 'signing in replaces the form key');
    }

    public function testASessionThatCannotTakeANewIdIsNotSignedIn(): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true);
        $this->session = new Session(new class extends MockArraySessionStorage {
            public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
            {
                return false;
            }
        });
        $this->session->start();
        $signIn = $this->signIn();
        $form = $this->form(['username' => 'admin', 'password' => 'pass']);

        try {
            $signIn->attempt($form, $this->session);
            $this->fail('the sign-in must stop when the session keeps its old ID');
        } catch (\RuntimeException) {
            $this->assertFalse($signIn->isSignedIn($this->session));
        }
    }

    public function testASignedInSessionSkipsTheChecks(): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true);
        $this->signIn()->attempt($this->form(['username' => 'admin', 'password' => 'pass']), $this->session);
        $this->checks->passwordSchema = false;

        $this->assertSame(SignInResult::SignedIn, $this->signIn()->attempt($this->post([]), $this->session));
    }

    public function testASignInIsForOneSiteAndRelease(): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true);
        $this->signIn()->attempt($this->form(['username' => 'admin', 'password' => 'pass']), $this->session);

        $this->assertFalse($this->signIn(release: '8.7.1/595/15')->isSignedIn($this->session));
        $this->assertFalse($this->signIn(site: 'clinic2')->isSignedIn($this->session));
        $this->assertSame(SignInResult::ShowForm, $this->signIn(site: 'clinic2')->attempt($this->post([]), $this->session));
    }

    public function testARequestWithoutTheFormShowsTheForm(): void
    {
        $this->assertSame(SignInResult::ShowForm, $this->signIn()->attempt($this->post([]), $this->session));
        $this->assertSame([], $this->checks->passwordsChecked);
    }

    public function testAnOldDatabaseGoesToTheCommandLine(): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true);
        $this->checks->passwordSchema = false;

        $result = $this->signIn()->attempt($this->form(['username' => 'admin', 'password' => 'pass']), $this->session);

        $this->assertSame(SignInResult::DatabaseTooOld, $result);
        $this->assertSame([], $this->checks->passwordsChecked);
    }

    public function testAStaleTokenExpiresTheForm(): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true);
        $signIn = $this->signIn();
        $signIn->formToken($this->session);

        $result = $signIn->attempt(
            $this->post(['upgrade_sign_in' => '1', 'csrf_token_form' => 'stale', 'username' => 'admin', 'password' => 'pass']),
            $this->session,
        );

        $this->assertSame(SignInResult::FormExpired, $result);
        $this->assertSame([], $this->checks->passwordsChecked);
    }

    public function testASessionWithoutAKeyExpiresTheForm(): void
    {
        $result = $this->signIn()->attempt(
            $this->post(['upgrade_sign_in' => '1', 'csrf_token_form' => 'anything']),
            $this->session,
        );

        $this->assertSame(SignInResult::FormExpired, $result);
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    #[DataProvider('rejectedProvider')]
    public function testRejectedSignIns(array $fields): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true);
        $this->checks->addUser('clerk', 'pass', administrator: false);

        $result = $this->signIn()->attempt($this->form($fields), $this->session);

        $this->assertSame(SignInResult::Rejected, $result);
        $this->assertFalse($this->signIn()->isSignedIn($this->session));
    }

    /**
     * @return array<string, array{array<string, string|list<string>>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function rejectedProvider(): array
    {
        return [
            'wrong password' => [['username' => 'admin', 'password' => 'nope']],
            'unknown user' => [['username' => 'ghost', 'password' => 'pass']],
            'not an administrator' => [['username' => 'clerk', 'password' => 'pass']],
            'username posted as a list' => [['username' => ['admin'], 'password' => 'pass']],
        ];
    }

    public function testAnAuthenticationCodeIsRequiredWhenRegistered(): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true, totpCode: '123456');

        $result = $this->signIn()->attempt($this->form(['username' => 'admin', 'password' => 'pass']), $this->session);

        $this->assertSame(SignInResult::Rejected, $result);
        $this->assertSame([], $this->checks->codesChecked, 'an empty code is not checked');
    }

    public function testAWrongAuthenticationCodeIsRejected(): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true, totpCode: '123456');

        $result = $this->signIn()->attempt(
            $this->form(['username' => 'admin', 'password' => 'pass', 'totp' => '654321']),
            $this->session,
        );

        $this->assertSame(SignInResult::Rejected, $result);
        $this->assertSame(['654321'], $this->checks->codesChecked);
        $this->assertSame([], $this->checks->codesAccepted);
    }

    public function testTheRightAuthenticationCodeSignsIn(): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true, totpCode: '123456', u2fKey: true);

        $result = $this->signIn()->attempt(
            $this->form(['username' => 'admin', 'password' => 'pass', 'totp' => ' 123456 ']),
            $this->session,
        );

        $this->assertSame(SignInResult::SignedIn, $result);
        $this->assertSame(['admin'], $this->checks->codesAccepted);
    }

    public function testAnAuthenticationCodeNeedsItsSchema(): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true, totpCode: '123456');
        $this->checks->totpSchema = false;

        $result = $this->signIn()->attempt(
            $this->form(['username' => 'admin', 'password' => 'pass', 'totp' => '123456']),
            $this->session,
        );

        $this->assertSame(SignInResult::SecondFactorUnsupported, $result);
        $this->assertSame([], $this->checks->codesChecked);
    }

    public function testAU2fKeyAloneGoesToTheCommandLine(): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true, u2fKey: true);

        $result = $this->signIn()->attempt($this->form(['username' => 'admin', 'password' => 'pass']), $this->session);

        $this->assertSame(SignInResult::SecondFactorUnsupported, $result);
        $this->assertFalse($this->signIn()->isSignedIn($this->session));
    }

    public function testTheFormTokenVerifiesAgainstTheSession(): void
    {
        $token = $this->signIn()->formToken($this->session);

        $this->assertTrue(CsrfUtils::verifyCsrfToken($token, $this->session, UpgradeSignIn::CSRF_SUBJECT));
        $this->assertSame($token, $this->signIn()->formToken($this->session), 'an existing key is kept');
    }

    public function testTheRunButtonWithItsTokenIsAccepted(): void
    {
        $this->signInAsAdministrator();
        $token = $this->signIn()->runToken($this->session);

        $this->assertTrue($this->signIn()->runAccepted($this->post(['upgrade_run' => '1', 'csrf_token_form' => $token]), $this->session));
    }

    public function testTheRunButtonNeedsItsOwnToken(): void
    {
        $this->signInAsAdministrator();
        $signIn = $this->signIn();
        $signInToken = $signIn->formToken($this->session);

        $this->assertNotSame($signInToken, $signIn->runToken($this->session));
        $this->assertFalse($signIn->runAccepted($this->post(['upgrade_run' => '1', 'csrf_token_form' => $signInToken]), $this->session));
        $this->assertFalse($signIn->runAccepted($this->post(['upgrade_run' => '1', 'csrf_token_form' => 'stale']), $this->session));
        $this->assertFalse($signIn->runAccepted($this->post(['upgrade_run' => '1']), $this->session));
    }

    public function testTheRunTokenAloneIsNotTheButton(): void
    {
        $this->signInAsAdministrator();
        $token = $this->signIn()->runToken($this->session);

        $this->assertFalse($this->signIn()->runAccepted($this->post(['csrf_token_form' => $token]), $this->session));
    }

    public function testTheRunButtonNeedsASignIn(): void
    {
        $token = $this->signIn()->runToken($this->session);

        $this->assertFalse($this->signIn()->runAccepted($this->post(['upgrade_run' => '1', 'csrf_token_form' => $token]), $this->session));
    }

    private function signInAsAdministrator(): void
    {
        $this->checks->addUser('admin', 'pass', administrator: true);
        $this->signIn()->attempt($this->form(['username' => 'admin', 'password' => 'pass']), $this->session);
    }

    private function signIn(string $site = 'default', string $release = self::RELEASE): UpgradeSignIn
    {
        return new UpgradeSignIn($this->checks, $site, $release);
    }

    /**
     * A sign-in post carrying a valid token for the test session.
     *
     * @param array<string, string|list<string>> $fields
     * @return InputBag<string>
     */
    private function form(array $fields): InputBag
    {
        $token = $this->signIn()->formToken($this->session);
        return $this->post(['upgrade_sign_in' => '1', 'csrf_token_form' => $token] + $fields);
    }

    /**
     * The fields as a request body, the way the page receives them. A list
     * value stands in for a field posted as `field[]=x`.
     *
     * @param array<string, string|list<string>> $fields
     * @return InputBag<string>
     */
    private function post(array $fields): InputBag
    {
        return Request::create('/sql_upgrade.php', 'POST', $fields)->request;
    }
}
