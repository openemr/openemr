<?php

/**
 * The heading of the encounter list opened for one issue
 * (interface/patient_file/history/encounters.php?issue=N) names the issue only when it belongs to
 * the open patient and the user may see the encounter list and issues of that type. Setup is
 * HTTP-only (see tests/Tests/WebUi/README.md): the test makes its own patients and users through
 * the new-patient form and the user administration page, and doesn't remove them, because neither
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

final class EncounterListIssueTitleTest extends TestCase
{
    private const FORM = '/interface/patient_file/summary/add_edit_issue.php';
    private const ENCOUNTERS = '/interface/patient_file/history/encounters.php';
    private const PASSWORD = 'Fixture-encounter-list-1';

    private static ?string $clinician = null;
    private static ?string $frontOffice = null;
    private static ?string $accounting = null;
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
            $message = 'The encounter list test needs a real webserver (Apache/nginx)';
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
     * Two patients, a Clinicians user, a Front Office user, an Accounting user, and one issue of
     * the first patient that the Clinicians user adds through the form. Made once per run.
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
        self::$accounting = $this->createUser($admin, $token, 'Accounting');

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
                'form_fname' => 'EncounterList',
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
        $username = 'fixture-enclist-' . bin2hex(random_bytes(4));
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
            ],
        ]);
    }

    private function encounterList(?string $username, int $pid): ResponseInterface
    {
        [$http] = $this->signInWithPatient($username, $pid);
        return $http->get($this->baseUrl . self::ENCOUNTERS . '?' . QueryString::build(['issue' => self::$issue]));
    }

    #[Test]
    public function aClinicianSeesTheTitleOfTheOpenPatientsIssue(): void
    {
        $response = $this->encounterList(self::$clinician, self::$patient);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString(self::$title, (string)$response->getBody());
    }

    #[Test]
    public function theTitleOfAnotherPatientsIssueIsNotShown(): void
    {
        $response = $this->encounterList(self::$clinician, self::$otherPatient);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Past Encounters for', (string)$response->getBody(), 'the list opens');
        $this->assertStringNotContainsString(self::$title, (string)$response->getBody());
    }

    /**
     * @return array<string, array{bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function patientProvider(): array
    {
        return [
            'the patient the issue belongs to' => [true],
            'another patient' => [false],
        ];
    }

    #[Test]
    #[DataProvider('patientProvider')]
    public function aFrontOfficeUserGetsNoTitle(bool $ownPatient): void
    {
        $response = $this->encounterList(self::$frontOffice, $ownPatient ? self::$patient : self::$otherPatient);

        $this->assertStringContainsString('Encounters not authorized', (string)$response->getBody());
        $this->assertStringNotContainsString(self::$title, (string)$response->getBody());
    }

    /**
     * Accounting may see the encounter list (encounter coding) but not medical problems, so the
     * list opens for the issue's own patient with a heading that doesn't name the issue.
     */
    #[Test]
    public function aUserWhoMayNotSeeTheIssueTypeGetsTheListWithoutTheTitle(): void
    {
        $response = $this->encounterList(self::$accounting, self::$patient);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('Encounters not authorized', (string)$response->getBody());
        $this->assertStringContainsString('Past Encounters for', (string)$response->getBody(), 'the list opens');
        $this->assertStringNotContainsString(self::$title, (string)$response->getBody());
    }
}
