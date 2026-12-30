<?php

/**
 * The insurance company search/add popup and its list take demographics (write or addonly) or
 * practice administration; updating an existing company takes demographics write or practice
 * administration. The patient selector used to copy insurance takes demographics. The billing note dialog shows and
 * saves only the open patient's encounters, and the EOB invoice page takes the form token on each
 * of its saves.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): admin adds the test's ACL groups, their
 * users, an insurance company, patients and an encounter through the usual pages. The groups are
 * removed afterwards; the rest is not, because it cannot be deleted over HTTP.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use Composer\Pcre\Preg;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class InsurancePagePermissionTest extends TestCase
{
    private const ACL_ADMIN = '/library/ajax/adminacl_ajax.php';
    private const INS_SEARCH = '/interface/practice/ins_search.php';
    private const INS_LIST = '/interface/practice/ins_list.php';
    private const BROWSE = '/interface/patient_file/summary/browse.php';
    private const EOB_INVOICE = '/interface/billing/sl_eob_invoice.php';
    private const BILLING_NOTE = '/interface/patient_file/history/edit_billnote.php';
    private const PASSWORD = 'Fixture-insurance-pages-1';
    private const APPOINTMENTS = 'Appointments (write,wsome optional)';
    private const DEMOGRAPHICS = 'Demographics (write,addonly optional)';
    private const PRACTICE = 'Practice Settings';

    /**
     * Users added this run, by the name the test gives them.
     *
     * @var array<string, string>
     */
    private static array $users = [];

    /**
     * Return value of each group added this run, by title. The groups are removed afterwards.
     *
     * @var array<string, string>
     */
    private static array $groups = [];

    /** Id of the insurance company added this run. */
    private static string $companyId = '';

    /** Name of the insurance company added this run. */
    private static string $companyName = '';

    private string $baseUrl = '';

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = self::baseUrl();
        if (self::client()->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The insurance page permission test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
        if (self::$companyId === '') {
            $this->addCompany();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$groups === []) {
            return;
        }
        [$admin, $token] = self::signIn(self::baseUrl(), 'admin', 'pass');
        foreach (self::$groups as $title => $returnValue) {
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
        self::assertSame(1, Preg::match('/var csrf_token_js = "([0-9a-f]+)"/', (string)$main->getBody(), $match), $username . ' signed in');
        $token = $match[1] ?? null;
        self::assertIsString($token);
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
     * Admin adds an insurance company through the popup.
     */
    private function addCompany(): void
    {
        [$admin, $token] = $this->admin();
        $name = 'Fixture Insurer ' . self::letters();
        $body = (string)$this->saveCompany($admin, $token, ['form_save' => 'Save as New', 'form_name' => $name])->getBody();
        $id = Preg::match('/set_insurance\("(\d+)"/', $body, $match) === 1 ? ($match[1] ?? null) : null;
        $this->assertIsString($id, 'company added: ' . $body);
        self::$companyId = $id;
        self::$companyName = $name;
    }

    /**
     * @param array<string, string> $fields
     */
    private function saveCompany(Client $http, string $token, array $fields): ResponseInterface
    {
        return $http->post($this->baseUrl . self::INS_SEARCH, ['form_params' => $fields + [
            'csrf_token_form' => $token,
            'form_id' => '',
            'form_attn' => '',
            'form_addr1' => '1 Main St',
            'form_addr2' => '',
            'form_city' => 'Montpelier',
            'form_state' => 'VT',
            'form_country' => 'USA',
            'form_zip' => '05602',
            'form_phone' => '',
            'form_cms_id' => 'FIXTURE',
            'form_ins_type_code' => '1',
            'form_partner' => '',
            'form_cqm_sop' => '',
        ]]);
    }

    /**
     * Name of the company added this run, as admin's popup shows it.
     */
    private function companyName(): string
    {
        [$admin] = $this->admin();
        $page = (string)$admin->get($this->baseUrl . self::INS_SEARCH, ['query' => ['ins' => self::$companyId]])->getBody();
        $this->assertSame(1, Preg::match("/name='form_name'[^>]*value='([^']*)'/", $page, $match), 'company shown');
        return html_entity_decode($match[1] ?? '', ENT_QUOTES);
    }

    /**
     * Signs in as a user added once per run, in an existing group or in a new group that admin
     * adds with only these permissions.
     *
     * @param list<string> $permissions ACO titles, as the ACL administration page lists them
     * @return array{Client, string}
     */
    private function signInAs(string $name, string $group, array $permissions = [], string $returnValue = 'write'): array
    {
        if (!isset(self::$users[$name])) {
            [$admin, $token] = $this->admin();
            if ($permissions !== []) {
                $group = 'Fixture ' . self::letters();
                $this->addGroup($admin, $token, $group, $permissions, $returnValue);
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
        return self::signIn($this->baseUrl, self::$users[$name], self::PASSWORD);
    }

    /**
     * @param list<string> $permissions
     */
    private function addGroup(Client $admin, string $token, string $title, array $permissions, string $returnValue): void
    {
        $acl = fn(array $fields): string => (string)$admin->post($this->baseUrl . self::ACL_ADMIN, [
            'form_params' => $fields + ['csrf_token_form' => $token, 'name' => $title, 'title' => $title, 'return_value' => $returnValue],
        ])->getBody();
        $added = $acl(['control' => 'acl', 'action' => 'add', 'identifier' => str_replace(' ', '', strtolower($title)), 'description' => 'Fixture group']);
        $this->assertStringContainsString('SUCCESS', $added, 'group added');
        self::$groups[$title] = $returnValue;
        $listing = $acl(['control' => 'aco', 'action' => 'list']);
        $ids = [];
        foreach ($permissions as $permission) {
            $found = Preg::match('/<title>' . preg_quote(htmlspecialchars($permission, ENT_XML1), '/') . '<\/title>\s*<id>(\d+)<\/id>/', $listing, $match);
            $this->assertSame(1, $found, $permission . ' listed');
            $ids[] = $match[1];
        }
        $acl(['control' => 'aco', 'action' => 'add', 'selection' => $ids]);
    }

    /**
     * @return array{Client, string}
     */
    private function admin(): array
    {
        return self::signIn($this->baseUrl, 'admin', 'pass');
    }

    private function assertRefused(ResponseInterface $response, string $what): void
    {
        $this->assertSame(403, $response->getStatusCode(), $what . ': ' . $response->getBody());
    }

    #[Test]
    public function theInsurancePagesTakeDemographicsOrPracticeAdministration(): void
    {
        [$http, $token] = $this->signInAs('Appointments', '', [self::APPOINTMENTS]);

        $this->assertRefused($http->get($this->baseUrl . self::INS_SEARCH), 'company search popup');
        $this->assertRefused($http->get($this->baseUrl . self::INS_LIST, ['query' => ['csrf_token_form' => $token, 'form_name' => '']]), 'company list');
        $this->assertRefused($this->saveCompany($http, $token, ['form_save' => 'Save as New', 'form_name' => 'Fixture Refused ' . self::letters()]), 'company add');
        $this->assertRefused($http->get($this->baseUrl . self::BROWSE, ['query' => ['browsenum' => '1']]), 'patient selector');
    }

    #[Test]
    public function demographicsAddonlySearchesAndAddsCompaniesButDoesNotChangeThem(): void
    {
        [$http, $token] = $this->signInAs('Addonly', '', [self::DEMOGRAPHICS], 'addonly');

        $this->assertSearchesAndAdds($http, $token);
        $this->assertStringNotContainsString("name='form_update'", (string)$http->get($this->baseUrl . self::INS_SEARCH)->getBody(), 'update not offered');

        $this->assertRefused($this->saveCompany($http, $token, [
            'form_update' => 'Update', 'form_id' => self::$companyId, 'form_name' => 'Fixture Changed ' . self::letters(),
        ]), 'company update');
        $this->assertRefused($this->saveCompany($http, $token, [
            'form_save' => 'Enregistrer', 'form_id' => self::$companyId, 'form_name' => 'Fixture Changed ' . self::letters(),
        ]), 'company update through a translated save');
        $this->assertSame(self::$companyName, $this->companyName(), 'company unchanged');
    }

    #[Test]
    public function frontOfficeSearchesAddsAndChangesCompanies(): void
    {
        [$http, $token] = $this->signInAs('Front', 'Front Office');

        $this->assertSearchesAndAdds($http, $token);
        $this->assertSame(200, $http->get($this->baseUrl . self::BROWSE, ['query' => ['browsenum' => '1']])->getStatusCode(), 'patient selector');
        $this->assertChangesTheCompany($http, $token);
    }

    #[Test]
    public function practiceAdministrationSearchesAddsAndChangesCompanies(): void
    {
        [$http, $token] = $this->signInAs('Practice', '', [self::PRACTICE]);

        $this->assertSearchesAndAdds($http, $token);
        $this->assertChangesTheCompany($http, $token);
    }

    private function assertSearchesAndAdds(Client $http, string $token): void
    {
        $this->assertStringContainsString("name='form_save'", (string)$http->get($this->baseUrl . self::INS_SEARCH)->getBody(), 'add offered');
        $list = $http->get($this->baseUrl . self::INS_LIST, ['query' => ['csrf_token_form' => $token, 'form_name' => self::$companyName]]);
        $this->assertSame(200, $list->getStatusCode());
        $this->assertStringContainsString(self::$companyName, (string)$list->getBody(), 'company listed');
        $added = $this->saveCompany($http, $token, ['form_save' => 'Save as New', 'form_name' => 'Fixture Added ' . self::letters()]);
        $this->assertStringContainsString('set_insurance(', (string)$added->getBody(), 'company added');
    }

    private function assertChangesTheCompany(Client $http, string $token): void
    {
        $this->assertStringContainsString("name='form_update'", (string)$http->get($this->baseUrl . self::INS_SEARCH)->getBody(), 'update offered');
        $renamed = 'Fixture Renamed ' . self::letters();
        $updated = $this->saveCompany($http, $token, ['form_update' => 'Update', 'form_id' => self::$companyId, 'form_name' => $renamed]);
        $this->assertStringContainsString('set_insurance(', (string)$updated->getBody(), 'company updated');
        $this->assertSame($renamed, $this->companyName());
        self::$companyName = $renamed;
    }

    /**
     * Adds a patient, opens its chart in admin's session and returns its pid.
     */
    private function addPatient(Client $admin, string $token): string
    {
        $lastName = 'Fixture' . self::letters();
        $admin->post($this->baseUrl . '/interface/new/new_patient_save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'form_create' => '1',
            'fname' => 'Billing',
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
        $this->openPatient($admin, $token, $first['id']);
        return $first['id'];
    }

    private function openPatient(Client $admin, string $token, string $pid): void
    {
        $admin->get($this->baseUrl . '/interface/patient_file/summary/demographics.php', ['query' => [
            'set_pid' => $pid, 'csrf_token_form' => $token,
        ]]);
    }

    /**
     * Adds an encounter for admin's session patient and returns its form_encounter id.
     */
    private function addEncounter(Client $admin, string $token, string $pid): string
    {
        $saved = (string)$admin->post($this->baseUrl . '/interface/forms/newpatient/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'new',
            'form_date' => '2026-12-01',
            'form_sensitivity' => 'normal',
            'facility_id' => '3',
            'billing_facility' => '3',
            'pc_catid' => '5',
            'reason' => 'Fixture billing encounter',
        ]])->getBody();
        $encounter = Preg::match('/setEncounter\([^,]+,\s*"?(\d+)"?/', $saved, $match) === 1 ? ($match[1] ?? null) : null;
        $this->assertIsString($encounter, 'encounter added: ' . $saved);
        $admin->get($this->baseUrl . '/interface/patient_file/encounter/encounter_top.php', ['query' => [
            'set_pid' => $pid, 'set_encounter' => $encounter, 'csrf_token_form' => $token,
        ]]);
        $summary = (string)$admin->get($this->baseUrl . '/interface/patient_file/encounter/forms.php')->getBody();
        $id = Preg::match('/openEncounterForm\(&quot;newpatient&quot;,[^,]*,\s*(?:&quot;)?(\d+)/', $summary, $found) === 1 ? ($found[1] ?? null) : null;
        $this->assertIsString($id, 'encounter form id found');
        return $id;
    }

    /**
     * The billing note of an encounter of admin's session patient, as its note dialog shows it.
     */
    private function billingNote(Client $admin, string $feid): string
    {
        $page = (string)$admin->get($this->baseUrl . self::BILLING_NOTE, ['query' => ['feid' => $feid]])->getBody();
        $this->assertSame(1, Preg::match('/<textarea[^>]*name=.form_note.[^>]*>(.*?)<\/textarea>/s', $page, $match), 'note shown');
        return html_entity_decode($match[1] ?? '', ENT_QUOTES);
    }

    #[Test]
    public function theBillingNoteIsTheOpenPatientsAndTheInvoicePageTakesTheToken(): void
    {
        [$admin, $token] = $this->admin();
        $first = $this->addPatient($admin, $token);
        $feid = $this->addEncounter($admin, $token, $first);
        $note = 'Fixture note ' . self::letters();
        $admin->post($this->baseUrl . self::BILLING_NOTE, ['query' => ['feid' => $feid], 'form_params' => [
            'csrf_token_form' => $token, 'form_submit' => 'Save', 'form_note' => $note,
        ]]);
        $this->assertSame($note, $this->billingNote($admin, $feid), 'note saved for the open patient');

        $this->addPatient($admin, $token);
        $this->assertRefused($admin->get($this->baseUrl . self::BILLING_NOTE, ['query' => ['feid' => $feid]]), 'note of another patient');
        $this->assertRefused($admin->post($this->baseUrl . self::BILLING_NOTE, ['query' => ['feid' => $feid], 'form_params' => [
            'csrf_token_form' => $token, 'form_submit' => 'Save', 'form_note' => 'Fixture changed',
        ]]), 'note save for another patient');

        foreach (['enc_billing_note' => 'Fixture changed', 'isLastClosed' => '3', 'form_save' => 'Save'] as $field => $value) {
            $response = $admin->post($this->baseUrl . self::EOB_INVOICE, ['query' => ['id' => $feid], 'form_params' => [$field => $value]]);
            $this->assertStringContainsString('Authentication Error', (string)$response->getBody(), $field . ' without the token');
        }

        $this->openPatient($admin, $token, $first);
        $this->assertSame($note, $this->billingNote($admin, $feid), 'note unchanged');
    }
}
