<?php

/**
 * HTTP-only fixtures for tests of encounter sensitivity: a patient with a normal and a
 * high-sensitivity encounter, each holding a clinical note, and a user in the stock Clinicians
 * group, which holds only `sensitivities|normal`. A therapy group and its encounters can be added
 * the same way.
 *
 * Setup drives the admin pages the way a browser would (see tests/Tests/WebUi/README.md). None of
 * what it adds can be deleted over HTTP, so it is left behind.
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
use OpenEMR\Common\Utils\Json;
use Psr\Http\Message\ResponseInterface;

use function Symfony\Component\String\u;

trait SensitiveEncounterFixtureTrait
{
    private const CLINICIAN_PASSWORD = 'Fixture-sensitive-encounter-1';

    private string $baseUrl = '';

    /**
     * Skips or fails the test without a real webserver, as the other WebUi tests do.
     */
    private function requireWebserver(): void
    {
        if (self::env('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            // @codeCoverageIgnoreStart
            // Defensive — only the front-controller job sets this, and it collects no coverage.
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
            // @codeCoverageIgnoreEnd
        }
        $this->baseUrl = self::env('OPENEMR_BASE_URL_API') ?? 'https://localhost';
        if (self::client()->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            // @codeCoverageIgnoreStart
            // Defensive — the jobs that run this suite sit behind Apache or nginx, which always
            // send a Server header.
            $message = 'Encounter sensitivity tests need a real webserver (Apache/nginx)';
            if (self::env('CI') !== null) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }
    }

    /**
     * Reads an environment variable, with null for one that is not set or is empty.
     */
    private static function env(string $name): ?string
    {
        $value = getenv($name, true);
        return is_string($value) && $value !== '' ? $value : null;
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
        $token = u((string)$main->getBody())->match('/var csrf_token_js = "([0-9a-f]+)"/')[1] ?? null;
        $this->assertIsString($token, $username . ' signed in');
        return [$http, $token];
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
     * Adds a patient and opens its chart in admin's session.
     *
     * @return string the patient's pid
     */
    private function addPatient(Client $admin, string $token): string
    {
        $lastName = 'Fixture' . self::letters();
        $admin->post($this->baseUrl . '/interface/new/new_patient_save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'form_create' => '1',
            'fname' => 'Sensitive',
            'lname' => $lastName,
            'mname' => '',
            'sex' => 'Female',
            'DOB' => '',
            'regdate' => '',
            'db_id' => '',
            'title' => '',
        ]]);
        $found = $admin->get($this->baseUrl . '/interface/main/finder/multi_patients_finder_ajax.php', ['query' => [
            'csrf_token_form' => $token, 'type' => 'by-name', 'search' => $lastName,
        ]]);
        $results = Json::decode((string)$found->getBody());
        $this->assertIsArray($results, 'patient search answered');
        $this->assertIsArray($results['results'] ?? null);
        $first = $results['results'][0] ?? null;
        $this->assertIsArray($first, 'patient added');
        $this->assertIsString($first['id'] ?? null);
        $admin->get($this->baseUrl . '/interface/patient_file/summary/demographics.php', ['query' => [
            'set_pid' => $first['id'], 'csrf_token_form' => $token,
        ]]);
        return $first['id'];
    }

    /**
     * Adds an encounter for admin's session patient and makes it the session encounter.
     *
     * @return string the encounter number
     */
    private function addEncounter(Client $admin, string $token, string $sensitivity): string
    {
        $saved = $admin->post($this->baseUrl . '/interface/forms/newpatient/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'new',
            'form_date' => '2026-12-01',
            'form_sensitivity' => $sensitivity,
            'facility_id' => '3',
            'billing_facility' => '3',
            'pc_catid' => '5',
            'reason' => 'Fixture ' . $sensitivity . ' encounter',
        ]]);
        $body = (string)$saved->getBody();
        $encounter = u($body)->match('/setEncounter\([^,]+,\s*"?(\d+)"?/')[1] ?? null;
        $this->assertIsString($encounter, $sensitivity . ' encounter added: ' . $body);
        return $encounter;
    }

    /**
     * Adds a therapy group, which also opens it in admin's session in place of a patient.
     *
     * @return string the group's id
     */
    private function addGroup(Client $admin, string $token): string
    {
        $saved = $admin->post($this->baseUrl . '/interface/therapy_groups/index.php', [
            'query' => ['method' => 'addGroup'],
            'form_params' => [
                'csrf_token_form' => $token,
                'save' => 'save',
                'group_name' => 'Fixture group ' . self::letters(),
                'group_start_date' => '2026-12-01',
                'group_end_date' => '',
                'group_type' => '1',
                'group_participation' => '1',
                'group_status' => '10',
                'group_notes' => '',
                'group_guest_counselors' => '',
                'counselors' => ['1'],
            ],
        ]);
        $body = (string)$saved->getBody();
        $groupId = u($body)->match('/name="group_id" value="(\d+)"/')[1] ?? null;
        $this->assertIsString($groupId, 'therapy group added: ' . $body);
        return $groupId;
    }

    /**
     * Opens the therapy group in the session in place of a patient, as the group's link does.
     */
    private function openGroup(Client $http, string $token, string $groupId): void
    {
        $opened = $http->get($this->baseUrl . '/interface/therapy_groups/index.php', ['query' => [
            'method' => 'groupDetails', 'group_id' => $groupId, 'csrf_token_form' => $token,
        ]]);
        $this->assertSame(200, $opened->getStatusCode(), 'therapy group opened');
    }

    /**
     * Adds an encounter for admin's open therapy group.
     *
     * @return string the encounter number
     */
    private function addGroupEncounter(Client $admin, string $token, string $sensitivity): string
    {
        $saved = $admin->post($this->baseUrl . '/interface/forms/newGroupEncounter/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'new',
            'form_date' => '2026-12-01',
            'form_sensitivity' => $sensitivity,
            'facility_id' => '3',
            'billing_facility' => '3',
            'pc_catid' => '5',
            'reason' => 'Fixture ' . $sensitivity . ' group encounter',
        ]]);
        $body = (string)$saved->getBody();
        $encounter = u($body)->match('/setEncounter\([^,]+,\s*"?(\d+)"?/')[1] ?? null;
        $this->assertIsString($encounter, $sensitivity . ' group encounter added: ' . $body);
        return $encounter;
    }

    /**
     * Gives the session encounter a new sensitivity, through the encounter form as admin.
     */
    private function setSensitivity(Client $admin, string $token, string $pid, string $encounter, string $sensitivity): void
    {
        $this->saveEncounter($admin, $token, $this->encounterFormId($admin, $token, $pid, $encounter), $sensitivity);
    }

    /**
     * Opens the encounter as admin and reads the id its encounter form posts back as `id`.
     */
    private function encounterFormId(Client $admin, string $token, string $pid, string $encounter): string
    {
        $this->openEncounter($admin, $token, $pid, $encounter);
        $summary = (string)$admin->get($this->baseUrl . '/interface/patient_file/encounter/forms.php')->getBody();
        $id = u($summary)->match('/openEncounterForm\(&quot;newpatient&quot;,[^,]*,\s*(?:&quot;)?(\d+)/')[1] ?? null;
        $this->assertIsString($id, 'encounter form id found');
        return $id;
    }

    /**
     * Saves the encounter form with the given id and sensitivity, as the signed-in user.
     */
    private function saveEncounter(Client $http, string $token, string $id, string $sensitivity): ResponseInterface
    {
        return $http->post($this->baseUrl . '/interface/forms/newpatient/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'update',
            'id' => $id,
            'form_date' => '2026-12-01',
            'form_sensitivity' => $sensitivity,
            'facility_id' => '3',
            'billing_facility' => '3',
            'pc_catid' => '5',
            'reason' => 'Fixture ' . $sensitivity . ' encounter',
        ]]);
    }

    /**
     * Adds a clinical note to admin's session encounter and returns its text.
     */
    private function addNote(Client $admin, string $token): string
    {
        $note = 'Fixture note ' . self::letters();
        $admin->post($this->baseUrl . '/interface/forms/clinical_notes/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'count' => ['1'],
            'code' => [''],
            'codetext' => [''],
            'code_date' => ['2026-12-01'],
            'description' => [$note],
            'clinical_notes_type' => [''],
            'clinical_notes_category' => [''],
        ]]);
        return $note;
    }

    /**
     * Adds a user in the stock Clinicians group and returns the username.
     */
    private function addClinician(Client $admin, string $token): string
    {
        return $this->addUser($admin, $token, 'Clinicians');
    }

    /**
     * Adds a user in this group, with the clinician's password, and returns the username.
     */
    private function addUser(Client $admin, string $token, string $group): string
    {
        $username = 'fixture-' . bin2hex(random_bytes(4));
        $admin->post($this->baseUrl . '/interface/usergroup/usergroup_admin.php', ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'new_user',
            'rumple' => $username,
            'stiltskin' => self::CLINICIAN_PASSWORD,
            'adminPass' => 'pass',
            'fname' => 'Fixture',
            'lname' => $group,
            'groupname' => 'Default',
            'access_group' => [$group],
        ]]);
        return $username;
    }

    /**
     * Asks to make the patient's encounter the session's, as an encounter list link does.
     */
    private function openEncounter(Client $http, string $token, string $pid, string $encounter): ResponseInterface
    {
        return $http->get($this->baseUrl . '/interface/patient_file/encounter/encounter_top.php', ['query' => [
            'set_pid' => $pid, 'set_encounter' => $encounter, 'csrf_token_form' => $token,
        ]]);
    }

    private function assertShows(ResponseInterface $response, string $text, string $what): void
    {
        $body = (string)$response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $what . ': ' . $body);
        $this->assertStringContainsString($text, $body, $what);
    }

    private function assertRefused(ResponseInterface $response, int $status, string $hidden, string $what): void
    {
        $body = (string)$response->getBody();
        $this->assertSame($status, $response->getStatusCode(), $what . ': ' . $body);
        $this->assertStringNotContainsString($hidden, $body, $what . ' shows nothing of the encounter');
    }
}
