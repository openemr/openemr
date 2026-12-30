<?php

/**
 * Pages answer only a signed-in session: every other request is sent to the login screen.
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

final class SessionRequiredPagesTest extends TestCase
{
    private const PAGES = [
        'finder' => '/interface/main/finder/dynamic_finder_ajax.php?site=default&sEcho=1',
        'demographics' => '/interface/patient_file/summary/demographics.php?site=default',
        'notes' => '/interface/patient_file/summary/pnotes_full.php?site=default',
        'messages' => '/interface/main/messages/messages.php?site=default',
        'encounter' => '/interface/patient_file/encounter/encounter_top.php?site=default',
        'new payment' => '/interface/billing/new_payment.php?site=default',
        'calendar event' => '/interface/main/calendar/add_edit_event.php?site=default',
        'order popup' => '/interface/orders/find_order_popup.php?site=default',
        'patient list report' => '/interface/reports/patient_list.php?site=default',
        'EDI history' => '/interface/billing/edih_view.php?site=default',
    ];

    private const REQUESTS = [
        'no session',
        'unknown session cookie',
        'signed out session',
        'login parameter without form',
        'login form, wrong password',
        'login form, unknown user',
        'login form, valid password',
    ];

    private string $baseUrl = '';

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        if ($this->newClient(new CookieJar())->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The session required pages test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function pageRequestProvider(): array
    {
        $cases = [];
        foreach (self::PAGES as $pageName => $path) {
            foreach (self::REQUESTS as $request) {
                $cases[$pageName . ': ' . $request] = [$path, $request];
            }
        }
        return $cases;
    }

    #[Test]
    #[DataProvider('pageRequestProvider')]
    public function theRequestIsSentToTheLoginScreen(string $path, string $request): void
    {
        $jar = new CookieJar();
        $http = $this->newClient($jar);
        $url = $this->baseUrl . $path;

        $body = match ($request) {
            'no session' => (string)$http->get($url)->getBody(),
            'unknown session cookie' => (string)$http->get($url, [
                'headers' => ['Cookie' => 'OpenEMR=' . bin2hex(random_bytes(16))],
            ])->getBody(),
            'signed out session' => $this->afterSignOut($http, $url),
            'login parameter without form' => (string)$http->get($url . '&auth=login')->getBody(),
            'login form, wrong password' => $this->postLoginFields($http, $url, 'admin', 'not-the-password'),
            'login form, unknown user' => $this->postLoginFields($http, $url, 'no-such-user-' . bin2hex(random_bytes(4)), 'pass'),
            'login form, valid password' => $this->postLoginFields($http, $url, 'admin', 'pass'),
            default => self::fail('Unknown request ' . $request),
        };

        $this->assertStringContainsString('login_screen.php', $body, 'the response sends the browser to the login screen');
        $this->assertStringNotContainsString('</html>', $body, 'no page is rendered');
        $this->assertStringNotContainsString('"aaData"', $body, 'no data is returned');

        $next = (string)$http->get($url)->getBody();
        $this->assertStringContainsString('login_screen.php', $next, 'the next request is still sent to the login screen');
        $this->assertStringNotContainsString('</html>', $next, 'the next request renders no page');
    }

    private function newClient(CookieJar $jar): Client
    {
        return new Client(['verify' => false, 'http_errors' => false, 'cookies' => $jar, 'allow_redirects' => true, 'timeout' => 30]);
    }

    private function postLoginFields(Client $http, string $url, string $user, string $password): string
    {
        return (string)$http->post($url . '&auth=login', [
            'form_params' => [
                'authUser' => $user,
                'clearPass' => $password,
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ])->getBody();
    }

    private function afterSignOut(Client $http, string $url): string
    {
        $http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => ['authUser' => 'admin', 'clearPass' => 'pass', 'languageChoice' => '1', 'new_login_session_management' => '1'],
        ]);
        $http->get($this->baseUrl . '/interface/main/main_screen.php?auth=logout&site=default');
        return (string)$http->get($url)->getBody();
    }
}
