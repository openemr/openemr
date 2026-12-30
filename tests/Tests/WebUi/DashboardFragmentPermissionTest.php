<?php

/**
 * The patient dashboard's fragments and the pages opened from it take the permission the dashboard
 * takes for the matching card: lab data needs patients/lab; vitals, immunizations, tracks and the
 * portal form renderers need patients/med; the fax encounter list needs patients/docs and
 * encounters/notes; the dashboard and the advance directive page need patients/demo, and saving an
 * advance directive needs patients/demo write or addonly. A user the dashboard turns away is also
 * not given the requested patient in the session.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): admin adds a patient with an encounter,
 * vitals and an immunization, an LBF layout, the test's ACL groups and its users through the
 * regular pages. The ACL groups and the LBF layout are removed afterwards; the patient and the
 * users are not, because neither can be deleted over HTTP.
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
use OpenEMR\Common\Http\QueryString;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class DashboardFragmentPermissionTest extends TestCase
{
    private const ACL_ADMIN = '/library/ajax/adminacl_ajax.php';
    private const PASSWORD = 'Fixture-dashboard-1';
    private const SUMMARY = '/interface/patient_file/summary/';

    private const APPOINTMENTS = 'Appointments (write,wsome optional)';
    private const DEMOGRAPHICS = 'Demographics (write,addonly optional)';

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

    private static int $patient = 0;
    private static string $marker = '';
    private static string $layout = '';

    private string $baseUrl = '';

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = self::baseUrl();
        if (self::client()->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The dashboard fragment test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
        if (self::$patient === 0) {
            $this->addPatientRecord();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$groups === [] && self::$layout === '') {
            return;
        }
        [$admin, $token] = self::signIn(self::baseUrl(), 'admin', 'pass');
        foreach (self::$groups as [$title, $returnValue]) {
            $admin->post(self::baseUrl() . self::ACL_ADMIN, ['form_params' => [
                'csrf_token_form' => $token, 'control' => 'acl', 'action' => 'remove', 'title' => $title, 'return_value' => $returnValue,
            ]]);
        }
        self::$groups = [];
        if (self::$layout !== '') {
            $admin->post(self::baseUrl() . '/interface/super/edit_layout.php', ['form_params' => [
                'csrf_token_form' => $token, 'formaction' => 'deletegroup', 'layout_id' => self::$layout, 'deletegroupid' => '',
            ]]);
            self::$layout = '';
        }
    }

    /**
     * Each endpoint, how the dashboard calls it, and what only a request that reaches its data prints.
     *
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function endpointProvider(): array
    {
        return [
            'shot record' => ['shot_record', 'GET', 'immunization lot'],
            'vitals fragment' => ['vitals_fragment', 'POST', 'vitals note'],
            'lab data fragment' => ['labdata_fragment', 'POST', 'No lab data documented'],
            'LBF fragment' => ['lbf_fragment', 'POST', 'None have been documented'],
            'tracks fragment' => ['track_anything_fragment', 'POST', 'No tracks have been documented'],
            'track history' => ['track_history', 'GET', 'Track Report'],
            'questionnaire render' => ['questionnaire', 'GET', 'Nothing to report'],
            'screening render' => ['sdoh', 'GET', 'Social Screening Tool'],
            'fax encounter list' => ['fax_encounters', 'GET', 'encounter reason'],
            'growth chart' => ['growth_chart', 'GET', 'growth chart'],
            'referral printout' => ['print_referral', 'GET', 'Referral Form'],
        ];
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function aFrontOfficeUserIsRefused(string $endpoint, string $method, string $marker): void
    {
        [$http, $token] = $this->signInAs('Front', 'Front Office');
        $this->openChart($http, $token);

        $response = $this->call($http, $token, $endpoint);

        $this->assertSame(403, $response->getStatusCode(), $endpoint . ': ' . $response->getBody());
        $this->assertStringNotContainsString($this->resolveMarker($marker), (string)$response->getBody(), $endpoint);
    }

    #[Test]
    #[DataProvider('endpointProvider')]
    public function anAdministratorGetsTheContent(string $endpoint, string $method, string $marker): void
    {
        [$http, $token] = self::signIn($this->baseUrl, 'admin', 'pass');
        $this->openChart($http, $token);

        $response = $this->call($http, $token, $endpoint);

        $this->assertSame(200, $response->getStatusCode(), $endpoint . ': ' . $response->getBody());
        $this->assertStringContainsString($this->resolveMarker($marker), (string)$response->getBody(), $endpoint);
    }

    #[Test]
    public function anLbfLayoutTheDashboardDoesNotListIsRefused(): void
    {
        [$http, $token] = self::signIn($this->baseUrl, 'admin', 'pass');
        $this->openChart($http, $token);

        $response = $http->post($this->baseUrl . self::SUMMARY . 'lbf_fragment.php?formname=vitals', [
            'form_params' => ['csrf_token_form' => $token],
        ]);

        $this->assertSame(403, $response->getStatusCode(), (string)$response->getBody());
        $this->assertStringNotContainsString('None have been documented', (string)$response->getBody());
    }

    #[Test]
    public function aUserTheDashboardTurnsAwayIsNotGivenThePatient(): void
    {
        [$http, $token] = $this->signInAs('Scheduler', '', 'write', [self::APPOINTMENTS]);

        $chart = $http->get($this->baseUrl . self::SUMMARY . 'demographics.php?set_pid=' . self::$patient . '&csrf_token_form=' . $token);

        $this->assertNotSame((string)self::$patient, $this->sessionPid($http, $token), 'the session patient');
        $this->assertSame(403, $chart->getStatusCode(), (string)$chart->getBody());
        $this->assertStringNotContainsString(self::$marker, (string)$chart->getBody());
    }

    #[Test]
    public function anAdministratorIsGivenThePatient(): void
    {
        [$http, $token] = self::signIn($this->baseUrl, 'admin', 'pass');

        $this->openChart($http, $token);

        $this->assertSame((string)self::$patient, $this->sessionPid($http, $token), 'the session patient');
    }

    #[Test]
    public function aUserWithoutDemographicsCannotOpenAdvanceDirectives(): void
    {
        [$http] = $this->signInAs('Scheduler', '', 'write', [self::APPOINTMENTS]);

        $response = $http->get($this->baseUrl . self::SUMMARY . 'advancedirectives.php');

        $this->assertSame(403, $response->getStatusCode(), (string)$response->getBody());
        $this->assertStringNotContainsString('form_adreviewed', (string)$response->getBody());
    }

    #[Test]
    public function viewingDemographicsIsNotEnoughToSaveAnAdvanceDirective(): void
    {
        [$admin, $adminToken] = self::signIn($this->baseUrl, 'admin', 'pass');
        $this->openChart($admin, $adminToken);
        $this->saveAdvanceDirective($admin, $adminToken, 'YES', '2020-01-02 03:04:05');
        $this->assertSame('YES', $this->advanceDirective($admin), 'admin saved it');

        [$viewer, $viewerToken] = $this->signInAs('DemoViewer', '', 'view', [self::DEMOGRAPHICS]);
        $this->openChart($viewer, $viewerToken);
        $this->assertSame('YES', $this->advanceDirective($viewer), 'the viewer sees it');
        $saved = $this->saveAdvanceDirective($viewer, $viewerToken, 'NO', '2021-01-02 03:04:05');

        $this->assertSame(403, $saved->getStatusCode(), (string)$saved->getBody());
        $this->assertSame('YES', $this->advanceDirective($admin), 'unchanged');
    }

    #[Test]
    public function addingDemographicsIsEnoughToSaveAnAdvanceDirective(): void
    {
        [$http, $token] = $this->signInAs('Front', 'Front Office');
        $this->openChart($http, $token);

        $saved = $this->saveAdvanceDirective($http, $token, 'NO', '2022-01-02 03:04:05');

        $this->assertSame(200, $saved->getStatusCode(), (string)$saved->getBody());
        $this->assertSame('NO', $this->advanceDirective($http));
    }

    private function call(Client $http, string $token, string $endpoint): ResponseInterface
    {
        $post = fn(string $path): ResponseInterface => $http->post($this->baseUrl . $path, [
            'form_params' => ['csrf_token_form' => $token],
        ]);
        return match ($endpoint) {
            'shot_record' => $http->get($this->baseUrl . self::SUMMARY . 'shot_record.php?output=html'),
            'vitals_fragment' => $post(self::SUMMARY . 'vitals_fragment.php'),
            'labdata_fragment' => $post(self::SUMMARY . 'labdata_fragment.php'),
            'lbf_fragment' => $post(self::SUMMARY . 'lbf_fragment.php?' . QueryString::build(['formname' => self::$layout])),
            'track_anything_fragment' => $post(self::SUMMARY . 'track_anything_fragment.php'),
            'track_history' => $http->get($this->baseUrl . '/interface/forms/track_anything/history.php'),
            'questionnaire' => $http->get($this->baseUrl . '/interface/forms/questionnaire_assessments/patient_portal.php?formid=999999999'),
            'sdoh' => $http->get($this->baseUrl . '/interface/forms/sdoh/patient_portal.php?formid=999999999'),
            'fax_encounters' => $http->get($this->baseUrl . '/interface/fax/fax_dispatch_newpid.php?p=' . self::$patient . '&csrf_token_form=' . $token),
            'growth_chart' => $http->get($this->baseUrl . '/interface/forms/vitals/growthchart/chart.php?html=1&pid=' . self::$patient . '&csrf_token_form=' . $token),
            'print_referral' => $http->get($this->baseUrl . '/interface/patient_file/transaction/print_referral.php'),
            default => throw new \LogicException('Unknown endpoint ' . $endpoint),
        };
    }

    private function resolveMarker(string $marker): string
    {
        return match ($marker) {
            'immunization lot' => 'LOT' . self::$marker,
            'vitals note' => 'Vitals' . self::$marker,
            'encounter reason' => 'Reason' . self::$marker,
            'growth chart' => self::$marker,
            default => $marker,
        };
    }

    private function sessionPid(Client $http, string $token): string
    {
        $response = $http->post($this->baseUrl . '/library/ajax/set_pt.php?csrf_token_form=' . $token, [
            'form_params' => ['mode' => 'session_key', 'key' => 'pid'],
        ]);
        return trim((string)$response->getBody(), "\" \n");
    }

    private function saveAdvanceDirective(Client $http, string $token, string $completed, string $reviewed): ResponseInterface
    {
        return $http->post($this->baseUrl . self::SUMMARY . 'advancedirectives.php', ['form_params' => [
            'csrf_token_form' => $token, 'form_yesno' => $completed, 'form_adreviewed' => $reviewed,
        ]]);
    }

    /**
     * The Completed choice the advance directive page shows for the open chart.
     */
    private function advanceDirective(Client $http): string
    {
        $page = (string)$http->get($this->baseUrl . self::SUMMARY . 'advancedirectives.php')->getBody();
        $found = preg_match('/<option value=[\'"](\w+)[\'"][^>]*selected/', $page, $match);
        return $found === 1 ? $match[1] : '';
    }

    private function openChart(Client $http, string $token): void
    {
        $url = $this->baseUrl . self::SUMMARY . 'demographics.php?set_pid=' . self::$patient . '&csrf_token_form=' . $token;
        $this->assertSame(200, $http->get($url)->getStatusCode(), 'the chart opens');
    }

    /**
     * Admin adds the patient, an encounter in it with vitals, an immunization, and an LBF layout
     * the dashboard lists that needs patients/med.
     */
    private function addPatientRecord(): void
    {
        [$admin, $token] = self::signIn($this->baseUrl, 'admin', 'pass');
        self::$marker = 'Fixture' . bin2hex(random_bytes(4));

        $form = (string)$admin->get($this->baseUrl . '/interface/new/new_comprehensive.php')->getBody();
        $this->assertSame(1, preg_match('/name="csrf_token_form" value="([^"]+)"/', $form, $formToken), 'the new-patient form prints a token');
        $saved = (string)$admin->post($this->baseUrl . '/interface/new/new_comprehensive_save.php', [
            'allow_redirects' => false,
            'form_params' => [
                'csrf_token_form' => $formToken[1],
                'form_fname' => 'Dashboard',
                'form_lname' => self::$marker,
                'form_DOB' => '2020-01-02',
                'form_sex' => 'Female',
            ],
        ])->getBody();
        $this->assertSame(1, preg_match('/set_pid=(\d+)/', $saved, $pid), 'the new-patient save names the new pid');
        self::$patient = (int)$pid[1];
        $this->openChart($admin, $token);

        $admin->post($this->baseUrl . '/interface/forms/newpatient/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'new',
            'form_date' => date('Y-m-d H:i'),
            'reason' => 'Reason' . self::$marker,
            'facility_id' => '3',
            'pc_catid' => '5',
        ]]);
        $admin->post($this->baseUrl . '/interface/forms/vitals/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'process' => 'true',
            'weight' => '30',
            'height' => '40',
            'note' => 'Vitals' . self::$marker,
        ]]);
        $admin->get($this->baseUrl . self::SUMMARY . 'immunizations.php?' . http_build_query([
            'mode' => 'add',
            'csrf_token_form' => $token,
            'id' => '',
            'uuid' => '',
            'administered_date' => date('Y-m-d H:i'),
            'cvx_code' => '08',
            'manufacturer' => 'Fixture',
            'lot_number' => 'LOT' . self::$marker,
            'note' => '',
        ]));

        $this->installForm($admin, $token, 'track_anything', 'Track anything');
        $this->installForm($admin, $token, 'sdoh', 'Social Screening Tool');

        self::$layout = 'LBF' . strtolower(self::$marker);
        $admin->post($this->baseUrl . '/interface/super/edit_layout_props.php', ['form_params' => [
            'csrf_token_form' => $token,
            'form_submit' => '1',
            'form_form_id' => self::$layout,
            'form_title' => 'Fixture ' . self::$marker,
            'form_subtitle' => '',
            'form_mapping' => 'Clinical',
            'form_seq' => '0',
            'form_activity' => '1',
            'form_repeats' => '1',
            'form_columns' => '4',
            'form_size' => '9',
            'form_issue' => '',
            'form_aco' => 'patients|med',
        ]]);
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
}
