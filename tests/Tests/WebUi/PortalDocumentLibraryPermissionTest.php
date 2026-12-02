<?php

/**
 * The portal document library (portal/lib/doc_lib.php) takes, for a staff session, the portal
 * permission the portal dashboard takes, and per handler the permission of what it does:
 * demographics to remove a review request and documents to chart one. Setup is HTTP-only (see
 * tests/Tests/WebUi/README.md): the test adds its own Front Office user through the user
 * administration page, and doesn't remove it, because users can't be deleted over HTTP.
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

final class PortalDocumentLibraryPermissionTest extends TestCase
{
    private const LIBRARY = '/portal/lib/doc_lib.php';
    private const PASSWORD = 'Fixture-front-office-1';

    private static ?string $frontOfficeUser = null;

    private string $baseUrl = '';

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        if ($this->client()->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The portal document library test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
    }

    private function client(): Client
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
    private function signIn(string $username, string $password): array
    {
        $http = $this->client();
        $http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $main = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => $username,
                'clearPass' => $password,
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $this->assertSame(1, preg_match('/var csrf_token_js = "([0-9a-f]+)"/', (string)$main->getBody(), $match), $username . ' signed in');
        return [$http, $match[1]];
    }

    /**
     * A Front Office user, added once per run by admin through the user administration page.
     *
     * @return array{Client, string}
     */
    private function signInAsFrontOffice(): array
    {
        if (self::$frontOfficeUser === null) {
            [$admin, $token] = $this->signIn('admin', 'pass');
            $username = 'fixture-front-' . bin2hex(random_bytes(4));
            $admin->post($this->baseUrl . '/interface/usergroup/usergroup_admin.php', [
                'form_params' => [
                    'csrf_token_form' => $token,
                    'mode' => 'new_user',
                    'rumple' => $username,
                    'stiltskin' => self::PASSWORD,
                    'adminPass' => 'pass',
                    'fname' => 'Fixture',
                    'lname' => 'Front',
                    'groupname' => 'Default',
                    'access_group' => ['Front Office'],
                ],
            ]);
            self::$frontOfficeUser = $username;
        }
        return $this->signIn(self::$frontOfficeUser, self::PASSWORD);
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(Client $http, string $token, array $fields): \Psr\Http\Message\ResponseInterface
    {
        return $http->post($this->baseUrl . self::LIBRARY, ['form_params' => $fields + ['csrf_token_form' => $token]]);
    }

    #[Test]
    public function aUserWithoutThePortalPermissionCannotRemoveAReviewRequest(): void
    {
        [$http, $token] = $this->signInAsFrontOffice();

        $response = $this->post($http, $token, ['handler' => 'audit_delete', 'update_id' => '1', 'delete_id' => '1']);

        $this->assertSame(403, $response->getStatusCode(), (string)$response->getBody());
    }

    #[Test]
    public function aUserWithoutThePortalPermissionCannotChartADocument(): void
    {
        [$http, $token] = $this->signInAsFrontOffice();

        $response = $this->post($http, $token, ['handler' => 'chart', 'cpid' => '1', 'docid' => 'fixture', 'content' => '<p>Fixture</p>']);

        $this->assertSame(403, $response->getStatusCode(), (string)$response->getBody());
    }

    #[Test]
    public function aUserWithThePortalPermissionReachesTheReviewList(): void
    {
        [$http, $token] = $this->signIn('admin', 'pass');

        // No such review request, so nothing is removed, but the request got past the permissions.
        $response = $this->post($http, $token, ['handler' => 'audit_delete', 'update_id' => '999999999', 'delete_id' => '1']);

        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $this->assertStringContainsString('"success":false', (string)$response->getBody());
    }

    #[Test]
    public function anUnknownHandlerIsRefused(): void
    {
        [$http, $token] = $this->signIn('admin', 'pass');

        $response = $this->post($http, $token, ['handler' => 'something-else', 'update_id' => '1']);

        $this->assertSame(403, $response->getStatusCode(), (string)$response->getBody());
    }
}
