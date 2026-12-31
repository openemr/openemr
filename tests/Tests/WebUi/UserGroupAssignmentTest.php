<?php

/**
 * A user who administers users without being a superuser can give an account only the access
 * groups whose permissions they hold themselves, both when adding a user and when updating one
 * (their own account included). A superuser can give any group.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): admin adds the test's ACL group and its
 * users through the administration pages. The group is removed afterwards; the users are made
 * inactive, because they cannot be deleted over HTTP.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use Composer\Pcre\Preg;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class UserGroupAssignmentTest extends TestCase
{
    private const ACL_ADMIN = '/library/ajax/adminacl_ajax.php';
    private const USER_SAVE = '/interface/usergroup/usergroup_admin.php';
    private const PASSWORD = 'Fixture-group-assignment-1';
    private const USER_ADMINISTRATION = 'Users/Groups/Logs Administration';
    private const DENIED = 'Saving denied';

    /** Title of the group added this run, with only user administration. */
    private static string $group = '';

    /** Username of the user administrator added this run. */
    private static string $userAdmin = '';

    /** @var list<string> usernames added this run */
    private static array $usernames = [];

    private string $baseUrl = '';

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = self::baseUrl();
        if (self::client()->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The user group assignment test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
        if (self::$userAdmin === '') {
            $this->addUserAdministrator();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$group === '') {
            return;
        }
        [$admin, $token] = self::signIn(self::baseUrl(), 'admin', 'pass');
        $list = (string)$admin->get(self::baseUrl() . self::USER_SAVE, ['query' => ['csrf_token_form' => $token]])->getBody();
        foreach (self::$usernames as $username) {
            if (Preg::match("/user_admin\\.php\\?id=(\\d+)[^>]*>" . preg_quote($username, '/') . '</', $list, $match) !== 1) {
                continue; // a refused user was not added
            }
            $admin->post(self::baseUrl() . self::USER_SAVE, ['form_params' => [
                'csrf_token_form' => $token, 'privatemode' => 'user_admin', 'mode' => 'update', 'id' => $match[1] ?? '',
                'fname' => 'Fixture', 'lname' => 'Groups', 'access_group' => [self::$group],
            ]]);
        }
        self::$usernames = [];
        $admin->post(self::baseUrl() . self::ACL_ADMIN, ['form_params' => [
            'csrf_token_form' => $token, 'control' => 'acl', 'action' => 'remove', 'title' => self::$group, 'return_value' => 'write',
        ]]);
        self::$group = '';
    }

    private static function baseUrl(): string
    {
        return getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
    }

    private static function client(): Client
    {
        return new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => true,
            'timeout' => 30,
        ]);
    }

    /**
     * Signs in and returns the client with the session's token, as the tabbed page has it.
     *
     * @return array{Client, string}
     */
    private static function signIn(string $baseUrl, string $username, string $password): array
    {
        $http = self::client();
        $http->get($baseUrl . '/interface/login/login.php?site=default');
        $main = $http->post($baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => $username,
                'clearPass' => $password,
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        self::assertTrue(Preg::match('/var csrf_token_js = "([0-9a-f]+)"/', (string)$main->getBody(), $match) === 1, $username . ' signed in');
        $token = $match[1] ?? null;
        self::assertIsString($token);
        return [$http, $token];
    }

    private static function letters(): string
    {
        $letters = '';
        for ($i = 0; $i < 8; $i++) {
            $letters .= chr(random_int(97, 122)); // a to z
        }
        return $letters;
    }

    /**
     * Admin adds a group with only user administration, and a user in it.
     */
    private function addUserAdministrator(): void
    {
        [$admin, $token] = self::signIn($this->baseUrl, 'admin', 'pass');
        $title = 'Fixture ' . self::letters();
        $acl = fn(array $fields): string => (string)$admin->post($this->baseUrl . self::ACL_ADMIN, [
            'form_params' => $fields + ['csrf_token_form' => $token, 'name' => $title, 'title' => $title, 'return_value' => 'write'],
        ])->getBody();
        $added = $acl(['control' => 'acl', 'action' => 'add', 'identifier' => str_replace(' ', '', strtolower($title)), 'description' => 'Fixture group']);
        $this->assertStringContainsString('SUCCESS', $added, 'group added');
        self::$group = $title;
        $listing = $acl(['control' => 'aco', 'action' => 'list']);
        $found = Preg::match('/<title>' . preg_quote(self::USER_ADMINISTRATION, '/') . '<\/title>\s*<id>(\d+)<\/id>/', $listing, $match);
        $this->assertSame(1, $found, 'user administration listed');
        $acl(['control' => 'aco', 'action' => 'add', 'selection' => [$match[1]]]);

        [self::$userAdmin] = $this->addUser($admin, $token, 'pass', $title);
        $this->assertSame([$title], $this->groupsOf(self::$userAdmin), 'user administrator added');
    }

    /**
     * Posts the new-user form and returns the username it asked for and the response body.
     *
     * @return array{string, string}
     */
    private function addUser(Client $http, string $token, string $myPassword, string $group): array
    {
        $username = 'fixture-' . bin2hex(random_bytes(4));
        self::$usernames[] = $username;
        $body = (string)$http->post($this->baseUrl . self::USER_SAVE, ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'new_user',
            'rumple' => $username,
            'stiltskin' => self::PASSWORD,
            'adminPass' => $myPassword,
            'fname' => 'Fixture',
            'lname' => 'Groups',
            'groupname' => 'Default',
            'access_group' => [$group],
        ]])->getBody();
        return [$username, $body];
    }

    /**
     * Id of a user, from admin's user list.
     */
    private function idOf(string $username): string
    {
        [$admin, $token] = self::signIn($this->baseUrl, 'admin', 'pass');
        $list = (string)$admin->get($this->baseUrl . self::USER_SAVE, ['query' => ['csrf_token_form' => $token]])->getBody();
        $found = Preg::match("/user_admin\\.php\\?id=(\\d+)[^>]*>" . preg_quote($username, '/') . '</', $list, $match);
        $this->assertSame(1, $found, $username . ' listed');
        return $match[1];
    }

    /**
     * Access groups of a user, as admin's user edit page selects them; empty when there is no
     * such user.
     *
     * @return list<string>
     */
    private function groupsOf(string $username): array
    {
        [$admin, $token] = self::signIn($this->baseUrl, 'admin', 'pass');
        $list = (string)$admin->get($this->baseUrl . self::USER_SAVE, ['query' => ['csrf_token_form' => $token]])->getBody();
        if (Preg::match("/user_admin\\.php\\?id=(\\d+)[^>]*>" . preg_quote($username, '/') . '</', $list, $match) !== 1) {
            return [];
        }
        $page = (string)$admin->get($this->baseUrl . '/interface/usergroup/user_admin.php', ['query' => [
            'id' => $match[1] ?? '', 'csrf_token_form' => $token,
        ]])->getBody();
        $this->assertSame(1, Preg::match('/<select id="access_group_id"[^>]*>(.*?)<\/select>/s', $page, $select), 'access groups shown');
        $options = $select[1] ?? null;
        $this->assertIsString($options);
        Preg::matchAll("/<option value='([^']*)'[^>]*\\bselected\\b/", $options, $selected);
        $groups = [];
        foreach ($selected[1] as $value) {
            $groups[] = html_entity_decode($value, ENT_QUOTES);
        }
        return $groups;
    }

    /**
     * Posts the user update form for a user, keeping their name.
     *
     * @param list<string> $groups
     * @param array<string, string> $extra more form fields
     */
    private function updateGroups(Client $http, string $token, string $id, array $groups, array $extra = []): string
    {
        $response = $http->post($this->baseUrl . self::USER_SAVE, ['form_params' => [
            'csrf_token_form' => $token,
            'privatemode' => 'user_admin',
            'mode' => 'update',
            'id' => $id,
            'fname' => 'Fixture',
            'lname' => 'Groups',
            'active' => 'on',
            'access_group' => $groups,
        ] + $extra]);
        $this->assertSame(200, $response->getStatusCode(), 'user page reached');
        return (string)$response->getBody();
    }

    #[Test]
    public function aUserAdministratorKeepsTheirOwnGroups(): void
    {
        [$http, $token] = self::signIn($this->baseUrl, self::$userAdmin, self::PASSWORD);
        $id = $this->idOf(self::$userAdmin);

        $body = $this->updateGroups($http, $token, $id, [self::$group, 'Physicians']);
        $this->assertStringContainsString(self::DENIED, $body);
        $this->assertSame([self::$group], $this->groupsOf(self::$userAdmin), 'group not added');

        $body = $this->updateGroups($http, $token, $id, [self::$group]);
        $this->assertStringNotContainsString(self::DENIED, $body);
        $this->assertSame([self::$group], $this->groupsOf(self::$userAdmin), 'own group kept');
    }

    #[Test]
    public function aUserAdministratorAddsUsersOnlyToGroupsTheyHold(): void
    {
        [$http, $token] = self::signIn($this->baseUrl, self::$userAdmin, self::PASSWORD);

        [$refused, $body] = $this->addUser($http, $token, self::PASSWORD, 'Clinicians');
        $this->assertStringContainsString(self::DENIED, $body);
        $this->assertSame([], $this->groupsOf($refused), 'user not added');

        [$added, $body] = $this->addUser($http, $token, self::PASSWORD, self::$group);
        $this->assertStringNotContainsString(self::DENIED, $body);
        $this->assertSame([self::$group], $this->groupsOf($added), 'user added to the shared group');
    }

    #[Test]
    public function aSuperuserGivesAnyGroup(): void
    {
        [$admin, $token] = self::signIn($this->baseUrl, 'admin', 'pass');
        [$username] = $this->addUser($admin, $token, 'pass', self::$group);

        $body = $this->updateGroups($admin, $token, $this->idOf($username), [self::$group, 'Physicians']);
        $this->assertStringNotContainsString(self::DENIED, $body);
        $groups = $this->groupsOf($username);
        sort($groups);
        $expected = [self::$group, 'Physicians'];
        sort($expected);
        $this->assertSame($expected, $groups);
    }

    #[Test]
    public function anEditKeepsTheUsername(): void
    {
        [$admin, $token] = self::signIn($this->baseUrl, 'admin', 'pass');
        [$username] = $this->addUser($admin, $token, 'pass', self::$group);
        $id = $this->idOf($username);
        $other = $username . '-other';

        $this->updateGroups($admin, $token, $id, [self::$group, 'Physicians'], ['username' => $other]);

        $this->assertSame($id, $this->idOf($username), 'username kept');
        $this->assertSame([], $this->groupsOf($other), 'no user with the other name');
        $groups = $this->groupsOf($username);
        sort($groups);
        $expected = [self::$group, 'Physicians'];
        sort($expected);
        $this->assertSame($expected, $groups, 'the rest of the edit is saved');
    }
}
