<?php

/**
 * Legacy page and AJAX entry points take the permission of the data they read or change: the
 * patient pickers and eligibility pages take demographics, the clinical rule, plan and AMC
 * settings take the medical record (or, for AMC items, encounter notes) permission, list items
 * can only be added where an Add button is shown and by users it is shown to, the reminder batch
 * takes the batch communication permission, and the birthday alert takes appointments.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): admin adds a patient, the test's ACL
 * groups and its users through the administration pages. The groups are removed afterwards; the
 * users and the patient are not, because neither can be deleted over HTTP. The source-order
 * counterpart is tests/Tests/Isolated/Common/Acl/LegacyEndpointPermissionOrderIsolatedTest.php.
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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class LegacyEndpointPermissionTest extends TestCase
{
    private const ACL_ADMIN = '/library/ajax/adminacl_ajax.php';
    private const PASSWORD = 'Fixture-legacy-endpoints-1';

    private const APPOINTMENTS = 'Appointments (write,wsome optional)';
    private const SUPERUSER = 'Superuser';
    private const BATCH_COMMUNICATION = 'Batch Communication Tool';
    private const DEMOGRAPHICS = 'Demographics (write,addonly optional)';
    private const ENCOUNTER_NOTES = 'Notes - my encounters (write,addonly optional)';

    /** A list a layout field shows with an Add button. */
    private const ADDABLE_LIST = 'refsource';
    /** A list no field shows with an Add button. */
    private const PLAIN_LIST = 'sex';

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

    /** Last name of the patient added this run. */
    private static string $lastName = '';

    /** Id of the patient added this run. */
    private static string $pid = '';

    private string $baseUrl = '';

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = self::baseUrl();
        if (self::client()->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The legacy endpoint permission test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
        if (self::$pid === '') {
            $this->addPatient();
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

    private static function letters(): string
    {
        $letters = '';
        for ($i = 0; $i < 8; $i++) {
            $letters .= chr(random_int(97, 122)); // a to z
        }
        return $letters;
    }

    private function addPatient(): void
    {
        [$admin, $token] = self::signIn($this->baseUrl, 'admin', 'pass');
        $lastName = 'Fixture' . self::letters();
        $admin->post($this->baseUrl . '/interface/new/new_patient_save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'form_create' => '1',
            'fname' => 'Legacy',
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
        $results = json_decode((string)$found->getBody(), true);
        $this->assertIsArray($results, 'patient search answered');
        $this->assertIsArray($results['results'] ?? null);
        $first = $results['results'][0] ?? null;
        $this->assertIsArray($first, 'patient added');
        $this->assertIsString($first['id'] ?? null);
        self::$lastName = ucwords($lastName);
        self::$pid = $first['id'];
    }

    /**
     * Signs in as a user added once per run, in an existing group or in a new group that admin adds
     * with only these permissions at this return value.
     *
     * @param list<string> $permissions ACO titles, as the ACL administration page lists them
     * @return array{Client, string}
     */
    private function signInAs(string $name, string $group, string $returnValue = '', array $permissions = []): array
    {
        if (!isset(self::$users[$name])) {
            [$admin, $token] = self::signIn($this->baseUrl, 'admin', 'pass');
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
        return self::signIn($this->baseUrl, self::$users[$name], self::PASSWORD);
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
     * @return array{Client, string}
     */
    private function appointmentsOnly(): array
    {
        return $this->signInAs('Appointments', '', 'write', [self::APPOINTMENTS]);
    }

    /**
     * @return array{Client, string}
     */
    private function admin(): array
    {
        return self::signIn($this->baseUrl, 'admin', 'pass');
    }

    /**
     * The patient pickers, each as a request for the patient added this run.
     *
     * @return array<string, ResponseInterface>
     */
    private function patientPickers(Client $http, string $token): array
    {
        return [
            'calendar popup' => $http->post($this->baseUrl . '/interface/main/calendar/find_patient_popup.php', ['form_params' => [
                'searchby' => 'Last', 'searchparm' => self::$lastName,
            ]]),
            'live patient search' => $http->post($this->baseUrl . '/interface/main/calendar/find_patient_popup.php', ['form_params' => [
                'csrf_token_form' => $token, 'patient_lookup' => '1', 'term' => self::$lastName,
            ]]),
            'multiple patient finder' => $http->get($this->baseUrl . '/interface/main/finder/multi_patients_finder.php', ['query' => [
                'csrf_token_form' => $token, 'patients' => self::$pid . ';',
            ]]),
            'multiple patient finder search' => $http->get($this->baseUrl . '/interface/main/finder/multi_patients_finder_ajax.php', ['query' => [
                'csrf_token_form' => $token, 'type' => 'by-name', 'search' => self::$lastName,
            ]]),
            'multiple patient finder by id' => $http->get($this->baseUrl . '/interface/main/finder/multi_patients_finder_ajax.php', ['query' => [
                'csrf_token_form' => $token, 'type' => 'patient-by-id', 'search' => self::$pid,
            ]]),
            'document patient picker' => $http->get($this->baseUrl . '/library/ajax/document_helpers.php', ['query' => [
                'csrf_token_form' => $token, 'term' => self::$lastName,
            ]]),
            'patient finder search' => $http->get($this->baseUrl . '/interface/main/finder/dynamic_finder_ajax.php', ['query' => [
                'sEcho' => '1', 'iDisplayStart' => '0', 'iDisplayLength' => '10', 'sSearch' => self::$lastName,
            ]]),
        ];
    }

    private function assertRefused(ResponseInterface $response, string $what): void
    {
        $body = (string)$response->getBody();
        $this->assertSame(403, $response->getStatusCode(), $what . ': ' . $body);
        if (self::$lastName !== '') {
            $this->assertStringNotContainsString(self::$lastName, $body, $what . ' shows no patient');
        }
    }

    private function assertReached(ResponseInterface $response, string $marker, string $what): void
    {
        $body = (string)$response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $what . ': ' . $body);
        $this->assertStringContainsString($marker, $body, $what);
    }

    #[Test]
    public function aUserWithoutDemographicsCannotSearchPatients(): void
    {
        [$http, $token] = $this->appointmentsOnly();

        foreach ($this->patientPickers($http, $token) as $what => $response) {
            $this->assertRefused($response, $what);
        }
    }

    #[Test]
    public function demographicsIsEnoughToSearchPatients(): void
    {
        [$http, $token] = $this->signInAs('Demographics', '', 'view', [self::DEMOGRAPHICS]);

        foreach ($this->patientPickers($http, $token) as $what => $response) {
            $this->assertReached($response, self::$lastName, $what);
        }
    }

    #[Test]
    public function anAdministratorSearchesPatients(): void
    {
        [$http, $token] = $this->admin();

        foreach ($this->patientPickers($http, $token) as $what => $response) {
            $this->assertReached($response, self::$lastName, $what);
        }
    }

    #[Test]
    public function theEligibilityPagesTakeDemographics(): void
    {
        [$http] = $this->appointmentsOnly();
        $this->assertRefused($http->get($this->baseUrl . '/interface/billing/edi_270.php'), 'eligibility batch');
        $this->assertRefused($http->get($this->baseUrl . '/interface/billing/edi_271.php'), 'eligibility response upload');

        [$admin] = $this->admin();
        $this->assertReached($admin->get($this->baseUrl . '/interface/billing/edi_270.php'), 'Eligibility 270 Inquiry Batch', 'eligibility batch');
        $this->assertReached($admin->get($this->baseUrl . '/interface/billing/edi_271.php'), 'EDI-271 Response File Upload', 'eligibility response upload');
    }

    /**
     * @param array<string, string> $fields
     */
    private function setting(Client $http, string $token, string $endpoint, array $fields): ResponseInterface
    {
        return $http->post($this->baseUrl . '/library/ajax/' . $endpoint, ['form_params' => $fields + ['csrf_token_form' => $token]]);
    }

    #[Test]
    public function clinicalRuleAndPlanSettingsTakeTheMedicalRecordPermission(): void
    {
        [$http, $token] = $this->signInAs('Front', 'Front Office');
        $patient = ['setting' => 'off', 'patient_id' => self::$pid];

        $this->assertRefused($this->setting($http, $token, 'rule_setting.php', $patient + ['rule' => 'rule_htn_bp_measure', 'type' => 'active_alert']), 'active alert');
        $this->assertRefused($this->setting($http, $token, 'rule_setting.php', $patient + ['rule' => 'rule_htn_bp_measure', 'type' => 'passive_alert']), 'passive alert');
        $this->assertRefused($this->setting($http, $token, 'rule_setting.php', $patient + ['rule' => 'rule_htn_bp_measure', 'type' => 'patient_reminder']), 'patient reminder');
        $this->assertRefused($this->setting($http, $token, 'plan_setting.php', $patient + ['plan' => 'dm_plan_cqm', 'type' => 'normal']), 'plan');

        // Without a patient the settings change nothing once the permission check passes.
        [$admin, $adminToken] = $this->admin();
        $noPatient = ['setting' => 'off'];
        $this->assertSame(200, $this->setting($admin, $adminToken, 'rule_setting.php', $noPatient + ['rule' => 'rule_htn_bp_measure', 'type' => 'active_alert'])->getStatusCode());
        $this->assertSame(200, $this->setting($admin, $adminToken, 'rule_setting.php', $noPatient + ['rule' => 'rule_htn_bp_measure', 'type' => 'patient_reminder'])->getStatusCode());
        $this->assertSame(200, $this->setting($admin, $adminToken, 'plan_setting.php', $noPatient + ['plan' => 'dm_plan_cqm', 'type' => 'normal'])->getStatusCode());
        $this->assertRefused($this->setting($admin, $adminToken, 'rule_setting.php', $noPatient + ['rule' => 'rule_htn_bp_measure', 'type' => 'other']), 'unknown setting type');
    }

    /**
     * Whether the patient added this run has an open records request, as admin sees it.
     */
    private function hasOpenRecordsRequest(): bool
    {
        [$admin, $token] = $this->admin();
        $admin->get($this->baseUrl . '/interface/patient_file/summary/demographics.php', ['query' => [
            'set_pid' => self::$pid, 'csrf_token_form' => $token,
        ]]);
        $page = (string)$admin->get($this->baseUrl . '/interface/patient_file/transaction/record_request.php')->getBody();
        $this->assertStringContainsString('Patient Records Request', $page);
        return str_contains($page, 'There is already an open patient record request.');
    }

    private function recordsRequest(Client $http, string $token, string $mode): ResponseInterface
    {
        return $this->setting($http, $token, 'amc_misc_data.php', [
            'amc_id' => 'provide_rec_pat_amc', 'complete' => 'false', 'mode' => $mode, 'patient_id' => self::$pid,
        ]);
    }

    #[Test]
    public function amcItemsTakeTheMedicalRecordOrEncounterNotesPermission(): void
    {
        $this->assertFalse($this->hasOpenRecordsRequest(), 'no open request to start with');

        [$front, $frontToken] = $this->signInAs('Front', 'Front Office');
        $this->assertRefused($this->recordsRequest($front, $frontToken, 'add_force'), 'records request');
        $this->assertFalse($this->hasOpenRecordsRequest(), 'records request not recorded');

        [$notes, $notesToken] = $this->signInAs('Notes', '', 'write', [self::ENCOUNTER_NOTES]);
        $this->assertSame(200, $this->recordsRequest($notes, $notesToken, 'add_force')->getStatusCode());
        $this->assertTrue($this->hasOpenRecordsRequest(), 'encounter notes user records the request');
        $this->assertSame(200, $this->recordsRequest($notes, $notesToken, 'remove')->getStatusCode());
        $this->assertFalse($this->hasOpenRecordsRequest(), 'encounter notes user removes the request');

        [$admin, $adminToken] = $this->admin();
        $this->assertSame(200, $this->recordsRequest($admin, $adminToken, 'add_force')->getStatusCode());
        $this->assertTrue($this->hasOpenRecordsRequest(), 'admin records the request');
        $this->assertSame(200, $this->recordsRequest($admin, $adminToken, 'remove')->getStatusCode());
        $this->assertFalse($this->hasOpenRecordsRequest(), 'admin removes the request');
    }

    private function addListItem(Client $http, string $token, string $listId, string $title): ResponseInterface
    {
        return $http->get($this->baseUrl . '/library/ajax/addlistitem.php', ['query' => [
            'csrf_token_form' => $token, 'listid' => $listId, 'newitem' => $title, 'newitem_abbr' => $title,
        ]]);
    }

    private function listShows(string $listId, string $title): bool
    {
        [$admin] = $this->admin();
        $response = $admin->get($this->baseUrl . '/interface/super/edit_list.php', ['query' => ['list_id' => $listId]]);
        $this->assertSame(200, $response->getStatusCode(), 'list editor opened');
        return str_contains((string)$response->getBody(), $title);
    }

    #[Test]
    public function listItemsAreAddedOnlyWhereTheAddButtonIsShown(): void
    {
        $title = 'Fixture ' . self::letters();

        [$front, $frontToken] = $this->signInAs('Front', 'Front Office');
        $this->assertRefused($this->addListItem($front, $frontToken, self::ADDABLE_LIST, $title), 'list item without the lists permission');
        $this->assertFalse($this->listShows(self::ADDABLE_LIST, $title), 'list item not added');

        [$admin, $adminToken] = $this->admin();
        $this->assertRefused($this->addListItem($admin, $adminToken, self::PLAIN_LIST, $title), 'list item on a list without an Add button');
        $this->assertFalse($this->listShows(self::PLAIN_LIST, $title), 'list item not added');

        // An existing title stops the request after the permission check, so nothing is added.
        $this->assertReached($this->addListItem($admin, $adminToken, self::ADDABLE_LIST, 'Newspaper'), 'Record already exist', 'list item on a list with an Add button');
    }

    #[Test]
    public function thePatientReminderBatchTakesTheSuperuserOrBatchCommunicationPermission(): void
    {
        [$front, $frontToken] = $this->signInAs('Front', 'Front Office');
        $this->assertRefused($this->setting($front, $frontToken, 'execute_pat_reminder.php', ['process_type' => 'process']), 'reminder batch');
        $this->assertRefused($this->setting($front, $frontToken, 'status_report.php', ['status_report_id' => '1']), 'report status');
        $this->assertRefused($front->get($this->baseUrl . '/library/ajax/collect_new_report_id.php', ['query' => ['csrf_token_form' => $frontToken]]), 'report id');

        // Without a report id the batch stops after the permission check.
        [$admin, $adminToken] = $this->admin();
        $this->assertReached($this->setting($admin, $adminToken, 'execute_pat_reminder.php', ['process_type' => 'process']), 'ERROR', 'reminder batch');
        $this->assertReached($this->setting($admin, $adminToken, 'status_report.php', []), 'ERROR', 'report status');

        // The Patient Reminders page takes Superuser; the batch job takes Batch Communication.
        foreach (['Superuser' => self::SUPERUSER, 'Batch' => self::BATCH_COMMUNICATION] as $name => $permission) {
            [$http, $token] = $this->signInAs($name, '', 'write', [$permission]);
            $this->assertReached($this->setting($http, $token, 'execute_pat_reminder.php', ['process_type' => 'process']), 'ERROR', $name . ' reminder batch');
            $this->assertReached($this->setting($http, $token, 'status_report.php', []), 'ERROR', $name . ' report status');
            $this->assertSame(200, $http->get($this->baseUrl . '/library/ajax/collect_new_report_id.php', ['query' => ['csrf_token_form' => $token]])->getStatusCode(), $name . ' report id');
        }
    }

    #[Test]
    public function theBirthdayAlertTakesTheAppointmentsPermission(): void
    {
        $fields = ['pid' => self::$pid, 'user_id' => '1', 'turnOff' => 'false'];

        [$demographics, $demographicsToken] = $this->signInAs('Demographics', '', 'view', [self::DEMOGRAPHICS]);
        $this->assertRefused($this->setting($demographics, $demographicsToken, 'turnoff_birthday_alert.php', $fields), 'birthday alert');

        [$appointments, $appointmentsToken] = $this->appointmentsOnly();
        $this->assertSame(200, $this->setting($appointments, $appointmentsToken, 'turnoff_birthday_alert.php', $fields)->getStatusCode());
    }

    #[Test]
    public function theFlowBoardTakesTheAppointmentsPermission(): void
    {
        $board = '/interface/patient_tracker/patient_tracker.php?skip_timeout_reset=1';

        [$demographics] = $this->signInAs('Demographics', '', 'view', [self::DEMOGRAPHICS]);
        $this->assertRefused($demographics->get($this->baseUrl . $board), 'flow board');

        [$appointments] = $this->appointmentsOnly();
        $this->assertSame(200, $appointments->get($this->baseUrl . $board)->getStatusCode());
    }

    #[Test]
    public function pagesRefuseAUserWithoutTheirPermission(): void
    {
        [$http, $token] = $this->appointmentsOnly();

        $pages = [
            'coding copay list' => $http->get($this->baseUrl . '/interface/patient_file/encounter/copay.php'),
            'coding cash receipt' => $http->get($this->baseUrl . '/interface/patient_file/encounter/cash_receipt.php', ['query' => ['csrf_token_form' => $token]]),
            'CAMOS prescription print' => $http->get($this->baseUrl . '/interface/forms/CAMOS/rx_print.php'),
            'clinical report run' => $http->post($this->baseUrl . '/library/ajax/execute_cdr_report.php', ['form_params' => ['csrf_token_form' => $token]]),
            'therapy group change' => $http->get($this->baseUrl . '/interface/therapy_groups/index.php', ['query' => [
                'method' => 'listGroups', 'deleteGroup' => '1', 'group_id' => '0',
            ]]),
            'portal template manager' => $http->get($this->baseUrl . '/portal/import_template_ui.php'),
            'portal template patient groups' => $http->get($this->baseUrl . '/portal/lib/patient_groups.php'),
        ];
        foreach ($pages as $what => $response) {
            $this->assertRefused($response, $what);
        }
    }
}
