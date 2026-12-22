<?php

/**
 * An administrator requires a user to choose a new password: the user's next
 * sign-in is held at Change Password, every other page sends them back there,
 * and the change clears the requirement and signs them out.
 *
 * Setup goes through the admin UI over HTTP, as the WebUi README asks: the
 * test creates its own user, so admin's password is never changed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use Composer\Pcre\Preg;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;

final class WebLoginForcedPasswordChangeTest extends TestCase
{
    private const CHANGE_PATH = '/interface/usergroup/user_info.php';
    private const FIRST_PASSWORD = 'Forced-Change-1st!';
    private const NEW_PASSWORD = 'Forced-Change-2nd!';

    private string $baseUrl;
    private ?Client $admin = null;
    private ?string $username = null;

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
            // @codeCoverageIgnoreStart
            // Defensive: only a local run without a webserver gets here; CI fails above.
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }
    }

    protected function tearDown(): void
    {
        // Users cannot be deleted from the UI, so leave the test user inactive.
        if ($this->admin instanceof Client && is_string($this->username)) {
            $this->saveUser($this->admin, $this->username, ['active' => false, 'force_new_password' => false]);
        }
    }

    #[Test]
    public function testARequiredChangeHoldsTheUserUntilTheyChooseANewPassword(): void
    {
        $this->admin = $this->buildHttp();
        $this->signIn($this->admin, 'admin', 'pass');
        $username = 'fpc' . bin2hex(random_bytes(4));
        $this->createUser($this->admin, $username);
        $this->username = $username;

        $this->saveUser($this->admin, $this->username, ['force_new_password' => true]);
        $this->assertTrue(
            $this->forceBoxIsTicked($this->admin, $this->username),
            'Edit User should show the requirement as set'
        );

        $user = $this->buildHttp(allowRedirects: false);
        $login = $this->signIn($user, $this->username, self::FIRST_PASSWORD);
        $this->assertSame(302, $login->getStatusCode(), 'Signing in should redirect');
        $this->assertStringContainsString(
            self::CHANGE_PATH,
            $login->getHeaderLine('Location'),
            'A user who must choose a new password should be sent to Change Password, not the tab shell'
        );

        foreach (['/interface/main/tabs/main.php', '/interface/main/finder/dynamic_finder.php'] as $page) {
            $resp = $user->get($this->baseUrl . $page);
            $this->assertSame(302, $resp->getStatusCode(), "{$page} should refuse a held user");
            $this->assertStringContainsString(
                self::CHANGE_PATH,
                $resp->getHeaderLine('Location'),
                "{$page} should send a held user back to Change Password"
            );
        }

        $changePage = $user->get($this->baseUrl . self::CHANGE_PATH);
        $this->assertSame(200, $changePage->getStatusCode(), 'Change Password should open for a held user');
        $csrfToken = $this->scriptCsrfToken((string) $changePage->getBody());
        $reuse = $user->post($this->baseUrl . '/interface/usergroup/user_info_ajax.php', [
            'form_params' => [
                'curPass' => self::FIRST_PASSWORD,
                'newPass' => self::FIRST_PASSWORD,
                'newPass2' => self::FIRST_PASSWORD,
                'csrf_token_form' => $csrfToken,
            ],
        ]);
        $this->assertStringContainsString(
            'Choose a password different from your current one.',
            (string) $reuse->getBody(),
            'A required change should refuse the current password, whatever the reuse setting'
        );

        $change = $user->post($this->baseUrl . '/interface/usergroup/user_info_ajax.php', [
            'form_params' => [
                'curPass' => self::FIRST_PASSWORD,
                'newPass' => self::NEW_PASSWORD,
                'newPass2' => self::NEW_PASSWORD,
                'csrf_token_form' => $csrfToken,
            ],
        ]);
        $changeBody = (string) $change->getBody();
        $this->assertStringContainsString('Password change successful', $changeBody);
        $this->assertStringContainsString('logout.php', $changeBody, 'The change should offer to sign in again');

        // The session is closed on the server, not only by the link the page offers.
        $after = $user->get($this->baseUrl . '/interface/main/finder/dynamic_finder.php?site=default');
        $this->assertStringContainsString(
            'login_screen.php',
            (string) $after->getBody(),
            'The held session should end once the password is changed'
        );

        $this->assertFalse(
            $this->forceBoxIsTicked($this->admin, $this->username),
            'Changing the password should clear the requirement'
        );

        $again = $this->signIn($this->buildHttp(allowRedirects: false), $this->username, self::NEW_PASSWORD);
        $this->assertSame(302, $again->getStatusCode(), 'Signing in with the new password should redirect');
        $this->assertStringContainsString(
            '/interface/main/tabs/main.php',
            $again->getHeaderLine('Location'),
            'With the requirement met, sign-in should reach the tab shell'
        );
    }

    #[Test]
    public function testTheRequirementSurvivesAnAdminPasswordResetInTheSameSave(): void
    {
        $this->admin = $this->buildHttp();
        $this->signIn($this->admin, 'admin', 'pass');
        $username = 'fpc' . bin2hex(random_bytes(4));
        $this->createUser($this->admin, $username);
        $this->username = $username;

        // The reset writes the requirement in the same statement as the new password.
        $this->saveUser($this->admin, $this->username, [
            'force_new_password' => true,
            'adminPass' => 'pass',
            'clearPass' => self::NEW_PASSWORD,
        ]);
        $this->assertTrue(
            $this->forceBoxIsTicked($this->admin, $this->username),
            'A reset and a tick in one save should leave the requirement set'
        );

        $login = $this->signIn($this->buildHttp(allowRedirects: false), $this->username, self::NEW_PASSWORD);
        $this->assertStringContainsString(self::CHANGE_PATH, $login->getHeaderLine('Location'));
    }

    #[Test]
    public function testARefusedResetLeavesTheRequirementAsItWas(): void
    {
        $this->admin = $this->buildHttp();
        $this->signIn($this->admin, 'admin', 'pass');
        $username = 'fpc' . bin2hex(random_bytes(4));
        $this->createUser($this->admin, $username);
        $this->username = $username;

        // The administrator's own password is wrong, so the reset is refused.
        $this->saveUser($this->admin, $this->username, [
            'force_new_password' => true,
            'adminPass' => 'not-the-admin-password',
            'clearPass' => self::NEW_PASSWORD,
        ]);
        $this->assertFalse(
            $this->forceBoxIsTicked($this->admin, $this->username),
            'A refused reset should not set the requirement ticked with it'
        );

        // A new password with no administrator password is an incomplete reset, not a checkbox-only save.
        $this->saveUser($this->admin, $this->username, [
            'force_new_password' => true,
            'adminPass' => '',
            'clearPass' => self::NEW_PASSWORD,
        ]);
        $this->assertFalse(
            $this->forceBoxIsTicked($this->admin, $this->username),
            'An incomplete reset should not set the requirement ticked with it'
        );

        $login = $this->signIn($this->buildHttp(allowRedirects: false), $this->username, self::FIRST_PASSWORD);
        $this->assertStringContainsString(
            '/interface/main/tabs/main.php',
            $login->getHeaderLine('Location'),
            'The old password should still sign in, with no hold'
        );
    }

    #[Test]
    public function testAnOlderFormCannotWithdrawARequirementSetWithANewerReset(): void
    {
        $this->admin = $this->buildHttp();
        $this->signIn($this->admin, 'admin', 'pass');
        $username = 'fpc' . bin2hex(random_bytes(4));
        $this->createUser($this->admin, $username);
        $this->username = $username;
        $this->saveUser($this->admin, $this->username, ['force_new_password' => true]);

        // One administrator opens the form against the first password, and another then resets it.
        $stale = $this->editForm($this->admin, $this->username);
        // last_update_password, which names the password, has one-second resolution.
        sleep(1);
        $this->saveUser($this->admin, $this->username, [
            'force_new_password' => true,
            'adminPass' => 'pass',
            'clearPass' => self::NEW_PASSWORD,
        ]);

        $box = $stale['force_new_password'];
        $this->assertInstanceOf(ChoiceFormField::class, $box);
        $box->untick();
        $resp = $this->admin->post($stale->getUri(), ['form_params' => $stale->getPhpValues()]);
        $this->assertSame(200, $resp->getStatusCode(), 'Saving Edit User should succeed');
        $this->assertTrue(
            $this->forceBoxIsTicked($this->admin, $this->username),
            'A form opened before the reset should not withdraw the requirement set with it'
        );
    }

    #[Test]
    public function testAnAdministratorCannotRequireTheirOwnPasswordChange(): void
    {
        $this->admin = $this->buildHttp();
        $this->signIn($this->admin, 'admin', 'pass');
        $username = 'fpc' . bin2hex(random_bytes(4));
        $this->createUser($this->admin, $username, 'Administrators');
        $this->username = $username;

        // The checkbox is hidden on an administrator's own account, so post the fields it would have sent.
        $self = $this->buildHttp();
        $this->signIn($self, $username, self::FIRST_PASSWORD);
        $form = $this->editForm($self, $username);
        $this->assertFalse($form->has('force_new_password'), 'The checkbox should be hidden on your own account');
        $values = $form->getPhpValues();
        $values['force_new_password_shown'] = '0';
        $values['force_new_password'] = '1';
        $resp = $self->post($form->getUri(), ['form_params' => $values]);
        $this->assertSame(200, $resp->getStatusCode(), 'Saving Edit User should succeed');

        $login = $this->signIn($this->buildHttp(allowRedirects: false), $username, self::FIRST_PASSWORD);
        $this->assertStringContainsString(
            '/interface/main/tabs/main.php',
            $login->getHeaderLine('Location'),
            'A save on your own account should not set the requirement'
        );
    }

    private function signIn(Client $http, string $username, string $password): ResponseInterface
    {
        return $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => $username,
                'clearPass' => $password,
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
    }

    private function createUser(Client $admin, string $username, string $group = 'Clinicians'): void
    {
        $url = $this->baseUrl . '/interface/usergroup/usergroup_admin_add.php';
        $page = new Crawler((string) $admin->get($url)->getBody(), $url);
        $this->assertCount(1, $page->filterXPath('//form[@id="new_user"]'), 'Add User form not found');
        $values = $page->filterXPath('//form[@id="new_user"]')->form()->getPhpValues();
        $values['rumple'] = $username;
        $values['stiltskin'] = self::FIRST_PASSWORD;
        $values['adminPass'] = 'pass';
        $values['fname'] = 'Forced';
        $values['lname'] = 'Change';
        $values['access_group'] = [$group];
        $resp = $admin->post($this->baseUrl . '/interface/usergroup/usergroup_admin.php', ['form_params' => $values]);
        $this->assertSame(200, $resp->getStatusCode(), 'Adding the user should succeed');
        $this->assertNotNull($this->editLink($admin, $username), 'The new user should appear on the Users page');
    }

    /**
     * Post the Edit User form back as loaded, as the page's script does, with
     * the given checkboxes and fields changed.
     *
     * @param array<string, bool|string> $changes checkbox name => ticked, or field name => value
     */
    private function saveUser(Client $admin, string $username, array $changes): void
    {
        $form = $this->editForm($admin, $username);
        foreach ($changes as $name => $value) {
            $field = $form[$name];
            if ($field instanceof ChoiceFormField && is_bool($value)) {
                $value ? $field->tick() : $field->untick();
            } elseif (is_string($value)) {
                $form[$name] = $value;
            }
        }
        $resp = $admin->post($form->getUri(), ['form_params' => $form->getPhpValues()]);
        $this->assertSame(200, $resp->getStatusCode(), 'Saving Edit User should succeed');
    }

    private function forceBoxIsTicked(Client $admin, string $username): bool
    {
        $field = $this->editForm($admin, $username)['force_new_password'];
        return $field instanceof ChoiceFormField && $field->hasValue();
    }

    private function editForm(Client $admin, string $username): Form
    {
        $link = $this->editLink($admin, $username);
        $this->assertNotNull($link, "No Edit User link for {$username}");
        $url = $this->baseUrl . '/interface/usergroup/' . $link;
        $page = new Crawler((string) $admin->get($url)->getBody(), $url);
        $this->assertCount(1, $page->filterXPath('//form[@id="user_form"]'), 'Edit User form not found');
        return $page->filterXPath('//form[@id="user_form"]')->form();
    }

    private function editLink(Client $admin, string $username): ?string
    {
        $url = $this->baseUrl . '/interface/usergroup/usergroup_admin.php';
        $links = (new Crawler((string) $admin->get($url)->getBody(), $url))
            ->filterXPath('//a[starts-with(@href, "user_admin.php?id=")]')
            ->reduce(static fn(Crawler $a): bool => trim($a->text()) === $username);
        return $links->count() === 1 ? $links->attr('href') : null;
    }

    /** user_info.php writes its token into the page's script with js_escape(). */
    private function scriptCsrfToken(string $body): string
    {
        if (!Preg::isMatch('/csrf_token_form:\s*"([a-f0-9]+)"/', $body, $matches)) {
            self::fail('csrf_token_form not found in the Change Password script');
        }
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
