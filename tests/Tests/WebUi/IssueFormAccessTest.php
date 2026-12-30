<?php

/**
 * Who may open and save the issue form (interface/patient_file/summary/add_edit_issue.php).
 * The form belongs to the session patient and takes the access rights of the issue types: a
 * Clinicians user adds and edits an issue, a Front Office user is refused. Setup is HTTP-only
 * (see tests/Tests/WebUi/README.md): the test makes its own patients and users through the
 * new-patient form and the user administration page, and doesn't remove them, because neither
 * can be deleted over HTTP.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use OpenEMR\Common\Http\QueryString;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;

final class IssueFormAccessTest extends TestCase
{
    private const FORM = '/interface/patient_file/summary/add_edit_issue.php';
    private const PASSWORD = 'Fixture-issue-form-1';
    private const DIAGNOSIS = 'ICD10:E11.9';

    private static ?string $clinician = null;
    private static ?string $frontOffice = null;
    private static int $patient = 0;
    private static int $otherPatient = 0;
    private static int $issue = 0;
    private static string $title = '';

    private string $baseUrl = '';

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        if (self::client()->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The issue form test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
        $this->createFixtures();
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
    private function signIn(string $username, string $password): array
    {
        $http = self::client();
        $http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $main = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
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
     * Signs in and opens a patient, as choosing one in the patient finder does.
     *
     * @return array{Client, string}
     */
    private function signInWithPatient(?string $username, int $pid): array
    {
        self::assertNotNull($username);
        [$http, $token] = $this->signIn($username, self::PASSWORD);
        $opened = $http->get($this->baseUrl . '/interface/patient_file/summary/demographics.php?' . http_build_query([
            'set_pid' => $pid,
            'csrf_token_form' => $token,
        ]));
        self::assertSame(200, $opened->getStatusCode(), $username . ' opens patient ' . $pid);
        return [$http, $token];
    }

    /**
     * Two patients, a Clinicians user, a Front Office user, and one issue of the first patient
     * that the Clinicians user adds through the form. Made once per run.
     */
    private function createFixtures(): void
    {
        if (self::$issue > 0) {
            return;
        }
        [$admin, $token] = $this->signIn('admin', 'pass');
        self::$patient = $this->createPatient($admin);
        self::$otherPatient = $this->createPatient($admin);
        self::$clinician = $this->createUser($admin, $token, 'Clinicians');
        self::$frontOffice = $this->createUser($admin, $token, 'Front Office');

        [$clinician, $clinicianToken] = $this->signInWithPatient(self::$clinician, self::$patient);
        self::$title = 'Fixture issue ' . bin2hex(random_bytes(4));
        $saved = $this->save($clinician, $clinicianToken, self::$patient, '', self::$title);
        self::assertSame(200, $saved->getStatusCode(), 'a Clinicians user adds an issue');
        self::assertSame(1, preg_match('/refreshIssue\("?(\d+)"?,/', (string)$saved->getBody(), $match), 'the save names the new issue');
        self::$issue = (int)$match[1];
    }

    private function createPatient(Client $admin): int
    {
        $form = (string)$admin->get($this->baseUrl . '/interface/new/new_comprehensive.php')->getBody();
        self::assertSame(1, preg_match('/name="csrf_token_form" value="([^"]+)"/', $form, $token), 'the new-patient form prints a token');
        $saved = (string)$admin->post($this->baseUrl . '/interface/new/new_comprehensive_save.php', [
            'allow_redirects' => false,
            'form_params' => [
                'csrf_token_form' => $token[1],
                'form_fname' => 'IssueForm',
                'form_lname' => 'Test' . bin2hex(random_bytes(3)),
                'form_DOB' => '1950-01-02',
                'form_sex' => 'Male',
            ],
        ])->getBody();
        self::assertSame(1, preg_match('/set_pid=(\d+)/', $saved, $pid), 'the new-patient save names the new pid');
        return (int)$pid[1];
    }

    private function createUser(Client $admin, string $token, string $accessGroup): string
    {
        $username = 'fixture-issue-' . bin2hex(random_bytes(4));
        $admin->post($this->baseUrl . '/interface/usergroup/usergroup_admin.php', [
            'form_params' => [
                'csrf_token_form' => $token,
                'mode' => 'new_user',
                'rumple' => $username,
                'stiltskin' => self::PASSWORD,
                'adminPass' => 'pass',
                'fname' => 'Fixture',
                'lname' => 'Issue',
                'groupname' => 'Default',
                'access_group' => [$accessGroup],
            ],
        ]);
        return $username;
    }

    /**
     * Posts the form's save for a medical problem: a new issue when $issue is empty.
     */
    private function save(Client $http, string $token, int $pid, string $issue, string $title): ResponseInterface
    {
        return $http->post($this->baseUrl . self::FORM, [
            'form_params' => [
                'csrf_token_form' => $token,
                'form_save' => '1',
                'issue' => $issue,
                'thispid' => (string)$pid,
                'thisenc' => '0',
                'form_type' => '0',
                'form_title' => $title,
                'form_begin' => '2026-01-02 00:00:00',
                'form_diagnosis' => self::DIAGNOSIS,
            ],
        ]);
    }

    /**
     * The title the form shows for the fixture issue, read as its Clinicians user.
     */
    private function storedTitle(): string
    {
        [$clinician] = $this->signInWithPatient(self::$clinician, self::$patient);
        $form = $clinician->get($this->baseUrl . self::FORM . '?' . QueryString::build(['issue' => self::$issue]));
        self::assertSame(200, $form->getStatusCode(), 'a Clinicians user opens the issue');
        return (string)(new Crawler((string)$form->getBody()))->filterXPath('//input[@name="form_title"]')->attr('value');
    }

    /**
     * The patient's issue list, read as the Clinicians user.
     */
    private function issueList(): string
    {
        [$clinician] = $this->signInWithPatient(self::$clinician, self::$patient);
        $list = $clinician->get($this->baseUrl . '/interface/patient_file/summary/stats_full.php?active=all');
        self::assertSame(200, $list->getStatusCode(), 'a Clinicians user opens the issue list');
        return (string)$list->getBody();
    }

    private static function assertRefused(ResponseInterface $response, string $message): void
    {
        $body = (string)$response->getBody();
        self::assertSame(403, $response->getStatusCode(), $message . ': ' . substr($body, 0, 200));
        self::assertStringNotContainsString(self::$title, $body, $message);
        self::assertStringNotContainsString(self::DIAGNOSIS, $body, $message);
        self::assertStringNotContainsString('<script', $body, $message);
    }

    #[Test]
    public function aClinicianAddsAndEditsAnIssue(): void
    {
        [$clinician, $token] = $this->signInWithPatient(self::$clinician, self::$patient);

        $blank = $clinician->get($this->baseUrl . self::FORM);
        $this->assertSame(200, $blank->getStatusCode(), 'the blank form opens');
        $this->assertStringContainsString("name='form_title'", (string)$blank->getBody());
        $this->assertStringContainsString(self::DIAGNOSIS, (string)$blank->getBody(), 'the blank form offers the active codes');

        $this->assertSame(self::$title, $this->storedTitle(), 'the form shows the issue it added');

        $edited = self::$title . ' edited';
        $saved = $this->save($clinician, $token, self::$patient, (string)self::$issue, $edited);
        $this->assertSame(200, $saved->getStatusCode(), 'the edit saves');
        $this->assertSame($edited, $this->storedTitle(), 'the form shows the edited title');

        // Put the title back for the tests that follow.
        $this->save($clinician, $token, self::$patient, (string)self::$issue, self::$title);
        $this->assertSame(self::$title, $this->storedTitle());
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function formProvider(): array
    {
        return [
            'the blank form' => [''],
            'the form for an issue' => ['issue=%d'],
            'the form for a new medical problem' => ['thistype=medical_problem'],
            'the form for a type that does not exist' => ['thistype=no_such_type'],
        ];
    }

    #[Test]
    #[DataProvider('formProvider')]
    public function aFrontOfficeUserIsRefusedTheForm(string $query): void
    {
        [$frontOffice] = $this->signInWithPatient(self::$frontOffice, self::$patient);

        $response = $frontOffice->get($this->baseUrl . self::FORM . '?' . sprintf($query, self::$issue));

        self::assertRefused($response, 'a Front Office user asks for ' . $this->dataName());
    }

    #[Test]
    public function aFrontOfficeUserIsRefusedTheSave(): void
    {
        [$frontOffice, $token] = $this->signInWithPatient(self::$frontOffice, self::$patient);
        $refused = 'Refused issue ' . bin2hex(random_bytes(4));

        self::assertRefused($this->save($frontOffice, $token, self::$patient, '', $refused), 'a Front Office user saves a new issue');
        self::assertRefused($this->save($frontOffice, $token, self::$patient, (string)self::$issue, $refused), 'a Front Office user saves an edit');

        $this->assertSame(self::$title, $this->storedTitle(), 'the issue keeps its title');
        $this->assertStringNotContainsString($refused, $this->issueList(), 'no issue was added');
    }

    #[Test]
    public function theFormIsRefusedForAPatientOtherThanTheOpenOne(): void
    {
        [$clinician, $token] = $this->signInWithPatient(self::$clinician, self::$otherPatient);
        $refused = 'Refused issue ' . bin2hex(random_bytes(4));

        self::assertRefused($clinician->get($this->baseUrl . self::FORM . '?' . QueryString::build(['issue' => self::$issue])), 'the issue of another patient');
        self::assertRefused($clinician->get($this->baseUrl . self::FORM . '?' . QueryString::build(['thispid' => self::$patient])), 'the blank form for another patient');
        self::assertRefused($this->save($clinician, $token, self::$patient, '', $refused), 'a new issue for another patient');
        self::assertRefused($this->save($clinician, $token, self::$patient, (string)self::$issue, $refused), 'an edit for another patient');
        self::assertRefused($this->save($clinician, $token, self::$otherPatient, (string)self::$issue, $refused), "an edit of another patient's issue");

        $this->assertSame(self::$title, $this->storedTitle(), 'the issue keeps its title');
        $this->assertStringNotContainsString($refused, $this->issueList(), 'no issue was added');
    }
}
