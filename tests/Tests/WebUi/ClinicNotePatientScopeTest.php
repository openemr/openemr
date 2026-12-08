<?php

/**
 * The Clinic Note page opens and saves only notes of the patient open in the
 * user's session: given another patient's note id, it neither shows the note
 * nor overwrites it, a user without the form's permission can't open it, and
 * nobody can save over a note that is e-signed and locked.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): admin registers the
 * Clinic Note form, adds two patients with an encounter each and a note in the
 * first, and adds the test's ACL group and users through the administration
 * pages. The group is removed afterwards; the users and the patients are not,
 * because neither can be deleted over HTTP.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class ClinicNotePatientScopeTest extends TestCase
{
    private const ACL_ADMIN = '/library/ajax/adminacl_ajax.php';
    private const CLINIC_NOTE = '/interface/forms/clinic_note/new.php';
    private const PASSWORD = 'Fixture-clinic-note-scope-1';
    private const DEMOGRAPHICS = 'Demographics (write,addonly optional)';
    private const ENCOUNTER_NOTES = 'Notes - my encounters (write,addonly optional)';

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

    /**
     * The two patients added this run, as [pid, encounter], the first with a note.
     *
     * @var array{owner?: array{int, int}, other?: array{int, int}}
     */
    private static array $patients = [];

    private static int $note = 0;
    private static string $noteText = '';

    private string $baseUrl = '';

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = self::baseUrl();
        if (self::client()->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The clinic note patient scope test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
        if (self::$note === 0) {
            $this->addPatientsAndNote();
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

    private static function marker(): string
    {
        return 'Fixture' . bin2hex(random_bytes(4));
    }

    /**
     * Eight random lowercase letters; ACL group titles take letters only.
     */
    private static function letters(): string
    {
        $letters = '';
        for ($i = 0; $i < 8; $i++) {
            $letters .= chr(random_int(97, 122)); // a to z
        }
        return $letters;
    }

    /**
     * @return array{Client, string}
     */
    private function admin(): array
    {
        return self::signIn($this->baseUrl, 'admin', 'pass');
    }

    /**
     * Admin registers the form, adds both patients with an encounter each, and writes a note in
     * the first patient's encounter.
     */
    private function addPatientsAndNote(): void
    {
        [$admin, $token] = $this->admin();
        $this->installForm($admin, $token, 'clinic_note', 'Clinic Note');
        self::$patients['owner'] = $this->addPatientWithEncounter($admin, $token);
        self::$patients['other'] = $this->addPatientWithEncounter($admin, $token);

        self::$noteText = self::marker();
        $this->openEncounter($admin, $token, self::$patients['owner']);
        $saved = $this->saveNote($admin, $token, 0, self::$noteText);
        $this->assertSame(200, $saved->getStatusCode(), 'admin saves the note');
        $page = (string)$admin->get($this->baseUrl . '/interface/patient_file/encounter/forms.php')->getBody();
        $this->assertSame(1, preg_match('/id="clinic_note~(\d+)"/', $page, $id), 'the encounter lists the note');
        self::$note = (int)$id[1];
    }

    /**
     * Registers a form that ships unregistered and installs its tables, as the Forms Administration
     * page does, unless that has been done already.
     */
    private function installForm(Client $admin, string $token, string $directory, string $title): void
    {
        $formsAdmin = $this->baseUrl . '/interface/forms_admin/forms_admin.php';
        $page = (string)$admin->get($formsAdmin)->getBody();
        $row = '/<span class=.text.>(\d+)<\/span>\s*<\/td>\s*<td>\s*' . preg_quote($title, '/') . '/';
        if (preg_match($row, $page) !== 1) {
            $page = (string)$admin->get($formsAdmin . '?' . http_build_query([
                'method' => 'register', 'name' => $directory, 'csrf_token_form' => $token,
            ]))->getBody();
        }
        $this->assertSame(1, preg_match($row, $page, $id), $title . ' registered');
        if (str_contains($page, 'id=' . $id[1] . '&method=install_db')) {
            $admin->get($formsAdmin . '?' . http_build_query([
                'id' => $id[1], 'method' => 'install_db', 'csrf_token_form' => $token,
            ]));
        }
    }

    /**
     * @return array{int, int} the new patient's pid and encounter
     */
    private function addPatientWithEncounter(Client $admin, string $token): array
    {
        $form = (string)$admin->get($this->baseUrl . '/interface/new/new_comprehensive.php')->getBody();
        $this->assertSame(1, preg_match('/name="csrf_token_form" value="([^"]+)"/', $form, $formToken), 'the new-patient form prints a token');
        $saved = (string)$admin->post($this->baseUrl . '/interface/new/new_comprehensive_save.php', [
            'allow_redirects' => false,
            'form_params' => [
                'csrf_token_form' => $formToken[1],
                'form_fname' => 'Clinic',
                'form_lname' => self::marker(),
                'form_DOB' => '2020-01-02',
                'form_sex' => 'Female',
            ],
        ])->getBody();
        $this->assertSame(1, preg_match('/set_pid=(\d+)/', $saved, $pid), 'the new-patient save names the new pid');
        $chart = $admin->get($this->baseUrl . '/interface/patient_file/summary/demographics.php', ['query' => [
            'set_pid' => $pid[1], 'csrf_token_form' => $token,
        ]]);
        $this->assertSame(200, $chart->getStatusCode(), 'the chart opens');
        $encounter = (string)$admin->post($this->baseUrl . '/interface/forms/newpatient/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'new',
            'form_date' => date('Y-m-d H:i'),
            'reason' => 'Clinic note fixture',
            'facility_id' => '3',
            'pc_catid' => '5',
        ]])->getBody();
        $this->assertSame(1, preg_match('/setEncounter\([^,]+,\s*"?(\d+)"?/', $encounter, $id), 'the encounter save names the new encounter');
        return [(int)$pid[1], (int)$id[1]];
    }

    /**
     * Opens a patient's chart and encounter in the user's session.
     *
     * @param array{int, int} $patient
     */
    private function openEncounter(Client $http, string $token, array $patient): void
    {
        [$pid, $encounter] = $patient;
        $chart = $http->get($this->baseUrl . '/interface/patient_file/summary/demographics.php', ['query' => [
            'set_pid' => $pid, 'csrf_token_form' => $token,
        ]]);
        $this->assertSame(200, $chart->getStatusCode(), 'the chart opens');
        $opened = $http->get($this->baseUrl . '/interface/patient_file/encounter/encounter_top.php', ['query' => [
            'set_pid' => $pid, 'set_encounter' => $encounter, 'csrf_token_form' => $token,
        ]]);
        $this->assertSame(200, $opened->getStatusCode(), 'the encounter opens');
    }

    /**
     * Signs in as a user added once per run, in an existing group or in a new group that admin adds
     * with only these permissions at this return value, with the other patient's encounter open.
     *
     * @param list<string> $permissions ACO titles, as the ACL administration page lists them
     * @return array{Client, string}
     */
    private function signInAs(string $name, string $group, string $returnValue = '', array $permissions = []): array
    {
        if (!isset(self::$users[$name])) {
            [$admin, $token] = $this->admin();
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
        [$http, $token] = self::signIn($this->baseUrl, self::$users[$name], self::PASSWORD);
        $this->assertArrayHasKey('other', self::$patients);
        $this->openEncounter($http, $token, self::$patients['other']);
        return [$http, $token];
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
     * Posts the Clinic Note page's Save, for a new note when the id is 0.
     */
    private function saveNote(Client $http, string $token, int $id, string $history): ResponseInterface
    {
        return $http->post($this->baseUrl . self::CLINIC_NOTE . '?' . http_build_query(['id' => $id === 0 ? '' : $id]), [
            'form_params' => [
                'csrf_token_form' => $token,
                'bn_save' => 'Save',
                'form_history' => $history,
                'form_examination' => '',
                'form_plan' => '',
                'fu_required' => '0',
                'fu_timing' => '',
            ],
        ]);
    }

    /**
     * The owner's encounter page, as admin sees it.
     */
    private function ownerEncounterPage(): string
    {
        [$admin, $token] = $this->admin();
        $this->assertArrayHasKey('owner', self::$patients);
        $this->openEncounter($admin, $token, self::$patients['owner']);
        $page = $admin->get($this->baseUrl . '/interface/patient_file/encounter/forms.php');
        $this->assertSame(200, $page->getStatusCode(), 'the encounter page opens');
        return (string)$page->getBody();
    }

    #[Test]
    public function anotherPatientsNoteIsNeitherShownNorOverwritten(): void
    {
        [$http, $token] = $this->signInAs('Notes', '', 'write', [self::DEMOGRAPHICS, self::ENCOUNTER_NOTES]);
        $overwrite = self::marker();

        $page = $http->get($this->baseUrl . self::CLINIC_NOTE, ['query' => ['id' => self::$note]]);
        $this->assertSame(404, $page->getStatusCode(), 'opening the other patient\'s note');
        $this->assertStringNotContainsString(self::$noteText, (string)$page->getBody(), 'the note is not shown');

        $saved = $this->saveNote($http, $token, self::$note, $overwrite);
        $this->assertSame(404, $saved->getStatusCode(), 'saving over the other patient\'s note');

        $owner = $this->ownerEncounterPage();
        $this->assertStringContainsString(self::$noteText, $owner, 'the note keeps its text');
        $this->assertStringNotContainsString($overwrite, $owner, 'the note is not overwritten');
    }

    #[Test]
    public function aUserWithoutTheFormPermissionCannotOpenANote(): void
    {
        [$http] = $this->signInAs('Front', 'Front Office');

        $page = $http->get($this->baseUrl . self::CLINIC_NOTE, ['query' => ['id' => self::$note]]);
        $this->assertSame(403, $page->getStatusCode(), 'opening a note without the form permission');
        $this->assertStringNotContainsString(self::$noteText, (string)$page->getBody(), 'the note is not shown');
    }

    #[Test]
    public function theOwnersNoteOpensForTheOwnersChart(): void
    {
        [$admin, $token] = $this->admin();
        $this->assertArrayHasKey('owner', self::$patients);
        $this->openEncounter($admin, $token, self::$patients['owner']);

        $page = $admin->get($this->baseUrl . self::CLINIC_NOTE, ['query' => ['id' => self::$note]]);
        $this->assertSame(200, $page->getStatusCode(), 'opening the patient\'s own note');
        $this->assertStringContainsString(self::$noteText, (string)$page->getBody(), 'the note is shown');
    }

    #[Test]
    public function aSignedAndLockedNoteIsNotSavedOver(): void
    {
        [$admin, $token] = $this->admin();
        $this->assertArrayHasKey('owner', self::$patients);
        [, $encounter] = self::$patients['owner'];
        $this->openEncounter($admin, $token, self::$patients['owner']);
        $text = self::marker();
        $this->assertSame(200, $this->saveNote($admin, $token, 0, $text)->getStatusCode(), 'admin saves a second note');

        // The newest note has the highest form id and the highest forms.id, which e-sign takes.
        $page = (string)$admin->get($this->baseUrl . '/interface/patient_file/encounter/forms.php')->getBody();
        preg_match_all('/id="clinic_note~(\d+)"/', $page, $ids);
        preg_match_all('/data-formdir="clinic_note" data-formid="(\d+)"/', $page, $signable);
        $notes = array_map(static fn(string $id): int => (int) $id, $ids[1]);
        $formsIds = array_map(static fn(string $id): int => (int) $id, $signable[1]);
        $this->assertNotEmpty($notes, 'the encounter lists the notes');
        $this->assertNotEmpty($formsIds, 'the notes can be signed');
        $note = max($notes);
        $signed = (string)$admin->post($this->baseUrl . '/interface/esign/index.php', [
            'query' => ['module' => 'form', 'method' => 'esign_form_submit'],
            'form_params' => [
                'password' => 'pass',
                'formId' => max($formsIds),
                'formDir' => 'clinic_note',
                'encounterId' => $encounter,
                'lock' => 'on',
            ],
        ])->getBody();
        $this->assertStringContainsString('"locked":true', $signed, 'admin signs and locks the note');

        $overwrite = self::marker();
        $saved = $this->saveNote($admin, $token, $note, $overwrite);
        $this->assertSame(403, $saved->getStatusCode(), 'saving over a locked note');

        $owner = $this->ownerEncounterPage();
        $this->assertStringContainsString($text, $owner, 'the locked note keeps its text');
        $this->assertStringNotContainsString($overwrite, $owner, 'the locked note is not changed');
    }
}
