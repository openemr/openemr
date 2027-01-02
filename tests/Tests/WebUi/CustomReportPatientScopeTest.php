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
use OpenEMR\Common\Http\QueryString;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Symfony\Component\String\u;

final class CustomReportPatientScopeTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const REPORT = '/interface/patient_file/report/custom_report.php';
    private const ISSUE_FORM = '/interface/patient_file/summary/add_edit_issue.php';
    private const UPLOAD = '/library/ajax/upload.php';
    private const CONTROLLER = '/controller.php';
    private const MEDICAL_RECORD = '3';

    private static string $openPatient = '';
    private static string $otherPatient = '';
    private static int $issue = 0;
    private static string $document = '';
    private static string $issueTitle = '';
    private static string $documentText = '';

    private ?Client $admin = null;
    private string $token = '';

    protected function setUp(): void
    {
        $this->requireWebserver();
        [$this->admin, $this->token] = $this->signIn('admin', 'pass');
        if (self::$document === '') {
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
        $response = $this->adminClient()->post($this->baseUrl . self::REPORT, [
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
        $admin = $this->adminClient();
        self::$openPatient = $this->addPatient($admin, $this->token);
        self::$otherPatient = $this->addPatient($admin, $this->token);
        self::$issueTitle = 'Scope issue ' . self::letters();
        self::$documentText = 'Scope document ' . self::letters();

        $this->openPatient(self::$otherPatient);
        $saved = $admin->post($this->baseUrl . self::ISSUE_FORM, [
            'form_params' => [
                'csrf_token_form' => $this->token,
                'form_save' => '1',
                'issue' => '',
                'thispid' => self::$otherPatient,
                'thisenc' => '0',
                'form_type' => '0',
                'form_title' => self::$issueTitle,
                'form_begin' => '2026-01-02 00:00:00',
            ],
        ]);
        $this->assertSame(200, $saved->getStatusCode(), 'admin adds an issue');
        $issueId = u((string) $saved->getBody())->match('/refreshIssue\("?(\d+)"?,/')[1] ?? null;
        $this->assertIsString($issueId, 'the save names the new issue');

        $filename = self::letters() . '.txt';
        $uploaded = $admin->post($this->baseUrl . self::UPLOAD, [
            'query' => [
                'patient_id' => self::$otherPatient,
                'parent_id' => self::MEDICAL_RECORD,
                'csrf_token_form' => $this->token,
            ],
            'multipart' => [['name' => 'file', 'filename' => $filename, 'contents' => self::$documentText]],
        ]);
        $this->assertSame(200, $uploaded->getStatusCode(), 'upload endpoint responds');
        $list = (string) $admin->get(
            $this->baseUrl . self::CONTROLLER . '?' . QueryString::build([
                'controller' => 'document',
                'action' => 'list',
                'patient_id' => self::$otherPatient,
            ])
        )->getBody();
        $id = u($list)->match('/' . preg_quote($filename, '/') . '-(\d+)/')[1] ?? null;
        $this->assertIsString($id, $filename . ' uploaded');

        self::$issue = (int) $issueId;
        self::$document = $id;
    }

    private function openPatient(string $pid): void
    {
        $opened = $this->adminClient()->get($this->baseUrl . '/interface/patient_file/summary/demographics.php', [
            'query' => [
                'set_pid' => $pid,
                'csrf_token_form' => $this->token,
            ],
        ]);
        $this->assertSame(200, $opened->getStatusCode(), 'admin opens patient ' . $pid);
    }

    private function adminClient(): Client
    {
        if ($this->admin === null) {
            throw new \LogicException('The HTTP client is not ready');
        }
        return $this->admin;
    }
}
