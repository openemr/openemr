<?php

/**
 * The custom patient report shows only issues and documents of the chart that is open.
 *
 * Setup is HTTP-only. Admin creates two throwaway patients, adds one medical
 * problem to the second patient, and uploads one text document to that patient.
 * The report is then posted once with the first patient open and once with the
 * second patient open.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use OpenEMR\Common\Http\QueryString;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Symfony\Component\String\u;

final class CustomReportPatientScopeTest extends TestCase
{
    private const REPORT = '/interface/patient_file/report/custom_report.php';
    private const ISSUE_FORM = '/interface/patient_file/summary/add_edit_issue.php';
    private const UPLOAD = '/library/ajax/upload.php';
    private const MEDICAL_RECORD = '3';

    private static int $openPatient = 0;
    private static int $otherPatient = 0;
    private static int $issue = 0;
    private static string $document = '';
    private static string $issueTitle = '';
    private static string $documentText = '';

    private string $baseUrl = '';
    private ?Client $http = null;
    private string $token = '';

    protected function setUp(): void
    {
        if (self::env('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            // @codeCoverageIgnoreStart
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
            // @codeCoverageIgnoreEnd
        }
        $this->baseUrl = self::env('OPENEMR_BASE_URL_API') ?: 'https://localhost';
        $http = new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => true,
            'timeout' => 30,
        ]);
        $this->http = $http;
        if ($http->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            // @codeCoverageIgnoreStart
            $message = 'The custom report patient scope test needs a real webserver (Apache/nginx)';
            if (self::env('CI') !== null) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }

        $this->signIn();
        if (self::$issue === 0) {
            $this->createFixture();
        }
    }

    #[Test]
    public function anotherPatientsIssueAndDocumentStayOutOfTheOpenChart(): void
    {
        $this->openPatient(self::$openPatient);
        $body = $this->report();
        $this->assertStringNotContainsString(self::$issueTitle, $body);
        $this->assertStringNotContainsString(self::$documentText, $body);
    }

    #[Test]
    public function theOpenChartsOwnIssueAndDocumentAreShown(): void
    {
        $this->openPatient(self::$otherPatient);
        $body = $this->report();
        $this->assertStringContainsString(self::$issueTitle, $body);
        $this->assertStringContainsString(self::$documentText, $body);
    }

    private function report(): string
    {
        $response = $this->client()->post($this->baseUrl . self::REPORT, [
            'form_params' => [
                'issue_' . self::$issue => '/',
                'documents' => [self::$document],
            ],
        ]);
        $this->assertSame(200, $response->getStatusCode(), 'the custom report opens');
        return (string) $response->getBody();
    }

    private function createFixture(): void
    {
        self::$openPatient = $this->createPatient();
        self::$otherPatient = $this->createPatient();
        self::$issueTitle = 'Scope issue ' . bin2hex(random_bytes(4));
        self::$documentText = 'Scope document ' . bin2hex(random_bytes(4));

        $this->openPatient(self::$otherPatient);
        $saved = $this->client()->post($this->baseUrl . self::ISSUE_FORM, [
            'form_params' => [
                'csrf_token_form' => $this->token,
                'form_save' => '1',
                'issue' => '',
                'thispid' => (string) self::$otherPatient,
                'thisenc' => '0',
                'form_type' => '0',
                'form_title' => self::$issueTitle,
                'form_begin' => '2026-01-02 00:00:00',
            ],
        ]);
        $this->assertSame(200, $saved->getStatusCode(), 'admin adds an issue');
        $issueId = u((string) $saved->getBody())->match('/refreshIssue\("?(\d+)"?,/')[1] ?? null;
        $this->assertIsString($issueId, 'the save names the new issue');
        self::$issue = (int) $issueId;

        $filename = 'scope-' . bin2hex(random_bytes(3)) . '.txt';
        $this->client()->post($this->baseUrl . self::UPLOAD, [
            'query' => [
                'patient_id' => (string) self::$otherPatient,
                'parent_id' => self::MEDICAL_RECORD,
                'csrf_token_form' => $this->token,
            ],
            'multipart' => [['name' => 'file', 'filename' => $filename, 'contents' => self::$documentText]],
        ]);
        $list = (string) $this->client()->get($this->baseUrl . '/controller.php?document&list&' . QueryString::build(['patient_id' => self::$otherPatient]))->getBody();
        $id = u($list)->match('/' . preg_quote($filename, '/') . '-(\d+)/')[1] ?? null;
        $this->assertIsString($id, $filename . ' uploaded');
        self::$document = $id;
    }

    private function createPatient(): int
    {
        $form = (string) $this->client()->get($this->baseUrl . '/interface/new/new_comprehensive.php')->getBody();
        $tokenValue = u($form)->match('/name="csrf_token_form" value="([^"]+)"/')[1] ?? null;
        $this->assertIsString($tokenValue, 'the new-patient form prints a token');
        $saved = (string) $this->client()->post($this->baseUrl . '/interface/new/new_comprehensive_save.php', [
            'allow_redirects' => false,
            'form_params' => [
                'csrf_token_form' => $tokenValue,
                'form_fname' => 'ReportScope',
                'form_lname' => 'Test' . bin2hex(random_bytes(3)),
                'form_DOB' => '1950-01-02',
                'form_sex' => 'Male',
            ],
        ])->getBody();
        $pid = u($saved)->match('/set_pid=(\d+)/')[1] ?? null;
        $this->assertIsString($pid, 'the new-patient save names the new pid');
        return (int) $pid;
    }

    private function openPatient(int $pid): void
    {
        $opened = $this->client()->get($this->baseUrl . '/interface/patient_file/summary/demographics.php?' . http_build_query([
            'set_pid' => $pid,
            'csrf_token_form' => $this->token,
        ]));
        $this->assertSame(200, $opened->getStatusCode(), 'admin opens patient ' . $pid);
    }

    private function signIn(): void
    {
        $http = $this->client();
        $http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $main = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $token = u((string) $main->getBody())->match('/var csrf_token_js = "([0-9a-f]+)"/')[1] ?? null;
        $this->assertIsString($token, 'admin signed in');
        $this->token = $token;
    }

    private function client(): Client
    {
        if ($this->http === null) {
            throw new \LogicException('The HTTP client is not ready');
        }
        return $this->http;
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        return is_string($value) ? $value : null;
    }
}
