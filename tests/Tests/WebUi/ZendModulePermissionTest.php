<?php

/**
 * The immunization and prescription template modules take the permission of the core pages they
 * belong with (patients/med and patients/rx), and the module manager's index takes
 * admin/manage_modules like its other actions. Setup is HTTP-only (see tests/Tests/WebUi/README.md):
 * the test adds its own Front Office user through the user administration page, and doesn't remove
 * it, because users can't be deleted over HTTP.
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ZendModulePermissionTest extends TestCase
{
    private const MODULES = '/interface/modules/zend_modules/public';
    private const PASSWORD = 'Fixture-front-office-1';

    private static ?string $frontOfficeUser = null;

    /**
     * The prescription template module, when this run enabled it, so it can be disabled again.
     */
    private static ?string $enabledModuleId = null;

    private string $baseUrl = '';

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        if (self::client()->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The module permission test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
        $this->enablePrescriptionTemplates();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$enabledModuleId === null) {
            return;
        }
        self::manageModule(getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost', self::$enabledModuleId, 'disable');
        self::$enabledModuleId = null;
    }

    /**
     * The prescription template module is off in a new install; admin turns it on in the module
     * manager, as a practice that prints with it does.
     */
    private function enablePrescriptionTemplates(): void
    {
        [$admin] = self::signIn($this->baseUrl, 'admin', 'pass');
        if ($admin->get($this->baseUrl . self::MODULES . '/prescription-html-template/default?id=1')->getStatusCode() !== 404) {
            return;
        }
        $manager = (string)$admin->get($this->baseUrl . self::MODULES . '/Installer/index')->getBody();
        self::assertSame(1, preg_match('/<tr id="(\d+)">(?:(?!<\/tr>).)*PrescriptionTemplates/s', $manager, $match), 'module listed');
        // Recorded first, so it is turned off again even if the enable request fails after it took effect.
        self::$enabledModuleId = $match[1];
        self::manageModule($this->baseUrl, $match[1], 'enable');
    }

    private static function manageModule(string $baseUrl, string $moduleId, string $action): void
    {
        [$admin] = self::signIn($baseUrl, 'admin', 'pass');
        $response = $admin->post($baseUrl . self::MODULES . '/Installer/manage', [
            'form_params' => ['modId' => $moduleId, 'modAction' => $action, 'mod_enc_menu' => '', 'mod_nick_name' => ''],
        ]);
        self::assertStringContainsStringIgnoringCase('success', (string)$response->getBody(), $action . ' module');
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

    /**
     * A Front Office user, added once per run by admin through the user administration page.
     */
    private function signInAsFrontOffice(): Client
    {
        if (self::$frontOfficeUser === null) {
            [$admin, $token] = self::signIn($this->baseUrl, 'admin', 'pass');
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
        return self::signIn($this->baseUrl, self::$frontOfficeUser, self::PASSWORD)[0];
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function pageProvider(): array
    {
        return [
            'immunization search' => ['/immunization/index'],
            'immunization report' => ['/immunization/report'],
            'prescription HTML template' => ['/prescription-html-template/default?id=1'],
            'prescription PDF template' => ['/prescription-pdf-template/default?id=1'],
            'module manager' => ['/Installer/index'],
        ];
    }

    #[Test]
    #[DataProvider('pageProvider')]
    public function aFrontOfficeUserIsRefused(string $path): void
    {
        $response = $this->signInAsFrontOffice()->get($this->baseUrl . self::MODULES . $path);

        $this->assertSame(403, $response->getStatusCode(), (string)$response->getBody());
    }

    /**
     * One page of each module that renders without a form or a saved record, with something only
     * that page shows. The report and PDF pages are behind the same module-wide checks.
     *
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function administratorPageProvider(): array
    {
        return [
            'immunization search' => ['/immunization/index', '<title>Immunization</title>'],
            'prescription HTML template' => ['/prescription-html-template/default?id=1', '.p-label{'],
            'module manager' => ['/Installer/index', '<title>Manage Modules</title>'],
        ];
    }

    #[Test]
    #[DataProvider('administratorPageProvider')]
    public function anAdministratorReachesThePage(string $path, string $marker): void
    {
        $response = self::signIn($this->baseUrl, 'admin', 'pass')[0]->get($this->baseUrl . self::MODULES . $path);

        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $this->assertStringContainsString($marker, (string)$response->getBody());
    }
}
