<?php

/**
 * The portal document library (portal/lib/doc_lib.php) takes, for a staff session, the portal
 * permission the portal dashboard takes, and per handler the permission of what it does:
 * demographics to remove a review request and documents (write or addonly) to chart one. Setup is
 * HTTP-only (see tests/Tests/WebUi/README.md): admin adds the test's ACL groups through the ACL
 * administration page and its users through the user administration page. The groups are removed
 * afterwards; the users are not, because users can't be deleted over HTTP.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class PortalDocumentLibraryPermissionTest extends TestCase
{
    private const LIBRARY = '/portal/lib/doc_lib.php';
    private const ACL_ADMIN = '/library/ajax/adminacl_ajax.php';
    private const PASSWORD = 'Fixture-portal-docs-1';

    private const PORTAL = 'Patient Portal';
    private const DEMOGRAPHICS = 'Demographics (write,addonly optional)';
    private const DOCUMENTS = 'Documents (write,addonly optional)';

    /**
     * Users added this run, by the name the test gives them.
     *
     * @var array<string, string>
     */
    private static array $users = [];

    /**
     * ACL groups added this run, as [title, return value], removed afterwards.
     *
     * @var list<array{string, string}>
     */
    private static array $groups = [];

    private string $baseUrl = '';

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = self::baseUrl();
        if (self::client()->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The portal document library test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$groups === []) {
            return;
        }
        [$admin, $token] = self::signIn(self::baseUrl(), 'admin', 'pass');
        foreach (self::$groups as [$title, $returnValue]) {
            $admin->post(self::baseUrl() . self::ACL_ADMIN, ['form_params' => [
                'csrf_token_form' => $token, 'control' => 'acl', 'action' => 'remove', 'title' => $title, 'return_value' => $returnValue,
            ]]);
        }
        self::$groups = [];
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
        self::assertSame(1, preg_match('/var csrf_token_js = "([0-9a-f]+)"/', (string)$main->getBody(), $match), $username . ' signed in');
        return [$http, $match[1]];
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
     * Signs in as a user added once per run, in an existing group or in a new group that admin adds
     * with only these permissions at this return value.
     *
     * @param list<string> $permissions ACO titles, as the ACL administration page lists them
     * @return array{Client, string}
     */
    private function signInAs(string $name, string $group, string $returnValue = '', array $permissions = []): array
    {
        if (!isset(self::$users[$name])) {
            [$admin, $token] = self::signIn($this->baseUrl, 'admin', 'pass');
            if ($permissions !== []) {
                $group = 'Fixture ' . self::letters();
                $this->addGroup($admin, $token, $group, $returnValue, $permissions);
            }
            $username = 'fixture-' . bin2hex(random_bytes(4));
            $admin->post($this->baseUrl . '/interface/usergroup/usergroup_admin.php', ['form_params' => [
                'csrf_token_form' => $token,
                'mode' => 'new_user',
                'rumple' => $username,
                'stiltskin' => self::PASSWORD,
                'adminPass' => 'pass',
                'fname' => 'Fixture',
                'lname' => $name,
                'groupname' => 'Default',
                'access_group' => [$group],
            ]]);
            self::$users[$name] = $username;
        }
        return self::signIn($this->baseUrl, self::$users[$name], self::PASSWORD);
    }

    /**
     * @param list<string> $permissions
     */
    private function addGroup(Client $admin, string $token, string $title, string $returnValue, array $permissions): void
    {
        $acl = fn(array $fields): string => (string)$admin->post($this->baseUrl . self::ACL_ADMIN, [
            'form_params' => $fields + ['csrf_token_form' => $token, 'name' => $title, 'title' => $title, 'return_value' => $returnValue],
        ])->getBody();
        $added = $acl(['control' => 'acl', 'action' => 'add', 'identifier' => str_replace(' ', '', strtolower($title)), 'description' => 'Fixture group']);
        $this->assertStringContainsString('SUCCESS', $added, 'group added');
        self::$groups[] = [$title, $returnValue];
        $listing = $acl(['control' => 'aco', 'action' => 'list']);
        $ids = [];
        foreach ($permissions as $permission) {
            $found = preg_match('/<title>' . preg_quote(htmlspecialchars($permission, ENT_XML1), '/') . '<\/title>\s*<id>(\d+)<\/id>/', $listing, $match);
            $this->assertSame(1, $found, $permission . ' listed');
            $ids[] = $match[1];
        }
        $acl(['control' => 'aco', 'action' => 'add', 'selection' => $ids]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(Client $http, string $token, array $fields): ResponseInterface
    {
        return $http->post($this->baseUrl . self::LIBRARY, ['form_params' => $fields + ['csrf_token_form' => $token]]);
    }

    private function removeReviewRequest(Client $http, string $token): ResponseInterface
    {
        // No such review request, so a request that gets past the permissions removes nothing.
        return $this->post($http, $token, ['handler' => 'audit_delete', 'update_id' => '999999999', 'delete_id' => '1']);
    }

    private function chart(Client $http, string $token): ResponseInterface
    {
        // No patient, so a request that gets past the permissions stops before anything is saved.
        return $this->post($http, $token, ['handler' => 'chart', 'cpid' => '', 'docid' => 'fixture', 'content' => '<p>Fixture</p>']);
    }

    private function assertRefused(ResponseInterface $response): void
    {
        $this->assertSame(403, $response->getStatusCode(), (string)$response->getBody());
    }

    private function assertReviewListReached(ResponseInterface $response): void
    {
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $this->assertStringContainsString('"success":false', (string)$response->getBody());
    }

    private function assertChartReached(ResponseInterface $response): void
    {
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $this->assertStringContainsString('Missing Patient ID', (string)$response->getBody());
    }

    #[Test]
    public function aUserWithoutThePortalPermissionIsRefused(): void
    {
        [$http, $token] = $this->signInAs('Front', 'Front Office');

        $this->assertRefused($this->removeReviewRequest($http, $token));
        $this->assertRefused($this->chart($http, $token));
    }

    #[Test]
    public function thePortalPermissionAloneIsNotEnoughForEitherHandler(): void
    {
        [$http, $token] = $this->signInAs('Portal', '', 'write', [self::PORTAL]);

        $this->assertRefused($this->removeReviewRequest($http, $token));
        $this->assertRefused($this->chart($http, $token));
    }

    #[Test]
    public function viewingDocumentsIsNotEnoughToChartOne(): void
    {
        [$http, $token] = $this->signInAs('Viewer', '', 'view', [self::PORTAL, self::DEMOGRAPHICS, self::DOCUMENTS]);

        $this->assertReviewListReached($this->removeReviewRequest($http, $token));
        $this->assertRefused($this->chart($http, $token));
    }

    #[Test]
    public function addingDocumentsIsEnoughToChartOne(): void
    {
        [$http, $token] = $this->signInAs('Adder', '', 'addonly', [self::PORTAL, self::DEMOGRAPHICS, self::DOCUMENTS]);

        $this->assertChartReached($this->chart($http, $token));
    }

    #[Test]
    public function anAdministratorReachesBothHandlers(): void
    {
        [$http, $token] = self::signIn($this->baseUrl, 'admin', 'pass');

        $this->assertReviewListReached($this->removeReviewRequest($http, $token));
        $this->assertChartReached($this->chart($http, $token));
    }

    #[Test]
    public function anUnknownHandlerIsRefused(): void
    {
        [$http, $token] = self::signIn($this->baseUrl, 'admin', 'pass');

        $this->assertRefused($this->post($http, $token, ['handler' => 'something-else', 'update_id' => '1']));
    }
}
