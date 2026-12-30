<?php

/**
 * The Clinical Notes form with no open chart (#15981): new.php and view.php refuse with a 403
 * instead of failing with a TypeError on the missing patient's uuid, and still open once a chart
 * is open. Setup is HTTP-only (see tests/Tests/WebUi/README.md): the test adds its own patient
 * through the new-patient form and doesn't remove it, because deleting a patient over HTTP needs
 * the allow_pat_delete global.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ClinicalNotesNoPatientTest extends TestCase
{
    private string $baseUrl = '';
    private Client $http;
    private string $token = '';

    /**
     * Signs in as admin, with no chart open, and keeps the session's token.
     */
    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        $this->http = new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => true,
            'timeout' => 30,
        ]);
        if ($this->http->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The Clinical Notes form test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
        $this->http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $main = $this->http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $this->assertSame(1, preg_match('/var csrf_token_js = "([0-9a-f]+)"/', (string)$main->getBody(), $match), 'signed in');
        $this->token = $match[1];
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function pageProvider(): array
    {
        return [
            'new.php' => ['/interface/forms/clinical_notes/new.php'],
            'view.php' => ['/interface/forms/clinical_notes/view.php'],
        ];
    }

    #[Test]
    #[DataProvider('pageProvider')]
    public function withNoChartOpenThePageIsRefused(string $page): void
    {
        $response = $this->http->get($this->baseUrl . $page);

        $body = (string)$response->getBody();
        $this->assertSame(403, $response->getStatusCode(), $page . ': ' . $body);
        $this->assertStringNotContainsString('TypeError', $body);
        $this->assertStringNotContainsString("name='my_form'", $body);
    }

    #[Test]
    #[DataProvider('pageProvider')]
    public function withAChartOpenThePageOpens(string $page): void
    {
        $this->openChart($this->addPatient());

        $response = $this->http->get($this->baseUrl . $page);

        $body = (string)$response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $page . ': ' . $body);
        $this->assertStringContainsString("name='my_form'", $body);
    }

    private function addPatient(): int
    {
        $form = (string)$this->http->get($this->baseUrl . '/interface/new/new_comprehensive.php')->getBody();
        $this->assertSame(1, preg_match('/name="csrf_token_form" value="([^"]+)"/', $form, $token), 'the new-patient form prints a token');
        $saved = (string)$this->http->post($this->baseUrl . '/interface/new/new_comprehensive_save.php', [
            'allow_redirects' => false,
            'form_params' => [
                'csrf_token_form' => $token[1],
                'form_fname' => 'ClinicalNotes',
                'form_lname' => 'Test' . bin2hex(random_bytes(3)),
                'form_DOB' => '1980-01-02',
                'form_sex' => 'Female',
            ],
        ])->getBody();
        $this->assertSame(1, preg_match('/set_pid=(\d+)/', $saved, $pid), 'the new-patient save names the new pid');
        return (int)$pid[1];
    }

    private function openChart(int $pid): void
    {
        $url = $this->baseUrl . '/interface/patient_file/summary/demographics.php?set_pid=' . $pid . '&csrf_token_form=' . $this->token;
        $this->assertSame(200, $this->http->get($url)->getStatusCode(), 'the chart opens');
    }
}
