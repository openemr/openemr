<?php

/**
 * Permission checks of the two ACL administration endpoints:
 *
 * - The module ACL editor (the Zend Acl module, opened from the module manager) takes
 *   admin/manage_modules for every action, and its ajax action also takes the session's form
 *   token.
 * - The ACL administration ajax endpoint (library/ajax/adminacl_ajax.php) takes admin/acl to list,
 *   and admin/acl at the write return value to add or remove memberships, groups and permissions.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): admin adds the test's ACL groups through the
 * ACL administration page and its users through the user administration page, and every check of
 * stored state reads it back over HTTP as admin. The groups are removed afterwards; the users are
 * not, because users can't be deleted over HTTP.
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * @phpstan-type SectionAcl array{
 *     group_allowed: list<string>,
 *     group_denied: list<string>,
 *     user_allowed: array<string, list<string>>,
 *     user_denied: array<string, list<string>>,
 * }
 */
final class AclAdministrationPermissionTest extends TestCase
{
    private const MODULES = '/interface/modules/zend_modules/public';
    private const MODULE_AJAX = self::MODULES . '/acl/ajax';
    private const ACL_ADMIN = '/library/ajax/adminacl_ajax.php';
    private const PASSWORD = 'Fixture-acl-admin-1';

    /**
     * The module whose module ACL the test reads and saves. Its top-level section has the module's
     * id, as the module ACL editor expects.
     */
    private const MODULE = 'Carecoordination';

    private const ACL_ADMINISTRATION = 'ACL Administration';
    private const PRACTICE_SETTINGS = 'Practice Settings';
    private const CALENDAR_SETTINGS = 'Calendar Settings';
    private const ACCOUNTING = 'Accounting';
    private const FRONT_OFFICE = 'Front Office';
    private const NOT_AUTHORIZED = 'ACL Administration Not Authorized';

    /**
     * Users added this run, by the name the test gives them.
     *
     * @var array<string, string>
     */
    private static array $users = [];

    /**
     * Groups of the users added this run, by the name the test gives the user.
     *
     * @var array<string, string>
     */
    private static array $userGroups = [];

    /**
     * ACL groups added this run, as [title, return value], removed afterwards.
     *
     * @var list<array{string, string}>
     */
    private static array $groups = [];

    private static ?string $moduleId = null;

    private static ?string $targetGroup = null;

    private string $baseUrl = '';

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = self::baseUrl();
        if (self::client()->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The ACL administration permission test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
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

    /**
     * @return array{Client, string}
     */
    private function signInAsAdmin(): array
    {
        return self::signIn($this->baseUrl, 'admin', 'pass');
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
            [$admin, $token] = $this->signInAsAdmin();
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
            self::$userGroups[$name] = $group;
        }
        return self::signIn($this->baseUrl, self::$users[$name], self::PASSWORD);
    }

    /**
     * @param list<string> $permissions
     */
    private function addGroup(Client $admin, string $token, string $title, string $returnValue, array $permissions): void
    {
        $added = $this->aclAdmin($admin, $token, [
            'control' => 'acl', 'action' => 'add', 'title' => $title, 'identifier' => str_replace(' ', '', strtolower($title)),
            'return_value' => $returnValue, 'description' => 'Fixture group',
        ]);
        $this->assertStringContainsString('SUCCESS', $added, 'group added');
        self::$groups[] = [$title, $returnValue];
        $ids = array_map(fn(string $permission): string => $this->acoId($admin, $token, $title, $returnValue, $permission), $permissions);
        $this->aclAdmin($admin, $token, ['control' => 'aco', 'action' => 'add', 'name' => $title, 'return_value' => $returnValue, 'selection' => $ids]);
    }

    private function acoId(Client $admin, string $token, string $group, string $returnValue, string $permission): string
    {
        $listing = $this->aclAdmin($admin, $token, ['control' => 'aco', 'action' => 'list', 'name' => $group, 'return_value' => $returnValue]);
        $found = preg_match('/<title>' . preg_quote(htmlspecialchars($permission, ENT_XML1), '/') . '<\/title>\s*<id>(\d+)<\/id>/', $listing, $match);
        $this->assertSame(1, $found, $permission . ' listed');
        return $match[1];
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    private function aclAdmin(Client $http, string $token, array $fields): string
    {
        return (string)$http->post($this->baseUrl . self::ACL_ADMIN, ['form_params' => $fields + ['csrf_token_form' => $token]])->getBody();
    }

    /**
     * @param array<string, string> $fields
     */
    private function moduleAjax(Client $http, array $fields): ResponseInterface
    {
        return $http->post($this->baseUrl . self::MODULE_AJAX, ['form_params' => $fields]);
    }

    /**
     * The module's id, as the module manager lists it.
     */
    private function moduleId(): string
    {
        if (self::$moduleId === null) {
            [$admin] = $this->signInAsAdmin();
            $manager = (string)$admin->get($this->baseUrl . self::MODULES . '/Installer/index')->getBody();
            $listed = preg_match('/<tr id="(\d+)">(?:(?!<\/tr>).)*' . self::MODULE . '/s', $manager, $match);
            $this->assertSame(1, $listed, 'module listed');
            self::$moduleId = $match[1];
        }
        return self::$moduleId;
    }

    /**
     * The module's sections, and the groups and users allowed and denied on each, as admin reads
     * them through the module ACL editor.
     *
     * @return array{sections: array<mixed>, acl: array<array-key, SectionAcl>}
     */
    private function moduleAclState(): array
    {
        [$admin, $token] = $this->signInAsAdmin();
        $sections = $this->moduleAjax($admin, ['csrf_token_form' => $token, 'ajax_mode' => 'get_sections_by_module', 'module_id' => $this->moduleId()]);
        $this->assertSame(200, $sections->getStatusCode(), (string)$sections->getBody());
        $sectionNames = json_decode((string)$sections->getBody(), true);
        $this->assertIsArray($sectionNames, 'sections listed');
        $this->assertArrayHasKey($this->moduleId(), $sectionNames, 'top-level section listed');
        $acl = [];
        foreach (array_keys($sectionNames) as $sectionId) {
            $rebuilt = $this->moduleAjax($admin, ['csrf_token_form' => $token, 'ajax_mode' => 'rebuild', 'selected_module' => '0-' . $sectionId]);
            $this->assertSame(200, $rebuilt->getStatusCode(), (string)$rebuilt->getBody());
            $acl[$sectionId] = self::sectionAcl(json_decode((string)$rebuilt->getBody(), true));
        }
        return ['sections' => $sectionNames, 'acl' => $acl];
    }

    /**
     * Who is allowed and denied on a section, from the rebuild request's reply, with every id as a
     * string.
     *
     * @return SectionAcl
     */
    private static function sectionAcl(mixed $rebuilt): array
    {
        self::assertIsArray($rebuilt, 'section ACL listed');
        $ids = static fn(mixed $list): array => array_values(array_map(
            strval(...),
            array_filter(is_array($list) ? $list : [], static fn(mixed $id): bool => is_int($id) || is_string($id)),
        ));
        $users = static function (mixed $byGroup) use ($ids): array {
            $users = [];
            foreach (is_array($byGroup) ? $byGroup : [] as $groupId => $userIds) {
                $users[(string)$groupId] = $ids($userIds);
            }
            return $users;
        };
        return [
            'group_allowed' => $ids($rebuilt['group_allowed'] ?? []),
            'group_denied' => $ids($rebuilt['group_denied'] ?? []),
            'user_allowed' => $users($rebuilt['user_allowed'] ?? []),
            'user_denied' => $users($rebuilt['user_denied'] ?? []),
        ];
    }

    /**
     * @return SectionAcl
     */
    private function topSectionAcl(): array
    {
        $acl = $this->moduleAclState()['acl'];
        $this->assertArrayHasKey($this->moduleId(), $acl);
        return $acl[$this->moduleId()];
    }

    /**
     * The fields the module ACL editor posts to save who is allowed and denied on the module's
     * top-level section.
     *
     * @param SectionAcl $sectionAcl
     * @return array<string, string>
     */
    private function saveSectionFields(array $sectionAcl): array
    {
        return [
            'ajax_mode' => 'save_acl',
            'selected_module' => '0-' . $this->moduleId(),
            'allowed_users' => (string)json_encode(self::editorIds('allowed', $sectionAcl['group_allowed'], $sectionAcl['user_allowed'])),
            'denied_users' => (string)json_encode(self::editorIds('denied', $sectionAcl['group_denied'], $sectionAcl['user_denied'])),
        ];
    }

    /**
     * The ids the module ACL editor gives the groups and users it lists as allowed or denied.
     *
     * @param list<string> $groupIds
     * @param array<string, list<string>> $userIds by group id
     * @return list<string>
     */
    private static function editorIds(string $kind, array $groupIds, array $userIds): array
    {
        $ids = [];
        foreach ($groupIds as $groupId) {
            $ids[] = 'li_user_group_' . $kind . '_' . $groupId . '-0';
        }
        foreach ($userIds as $groupId => $users) {
            foreach ($users as $userId) {
                $ids[] = 'li_user_group_' . $kind . '_' . $groupId . '-' . $userId;
            }
        }
        return $ids;
    }

    /**
     * A user's memberships, the ACL groups, and the permissions of a group, as admin lists them.
     *
     * @return list<string>
     */
    private function aclAdministrationState(string $username, string $group, string $returnValue): array
    {
        [$admin, $token] = $this->signInAsAdmin();
        return [
            $this->aclAdmin($admin, $token, ['control' => 'membership', 'action' => 'list', 'name' => $username]),
            $this->aclAdmin($admin, $token, ['control' => 'acl', 'action' => 'list']),
            $this->aclAdmin($admin, $token, ['control' => 'aco', 'action' => 'list', 'name' => $group, 'return_value' => $returnValue]),
        ];
    }

    /**
     * @return list<string>
     */
    private static function activeGroups(string $membership): array
    {
        self::assertSame(1, preg_match('/<active>(.*)<\/active>/s', $membership, $active), 'membership listed');
        preg_match_all('/<value>([^<]*)<\/value>/', $active[1], $values);
        return $values[1];
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function modulePageProvider(): array
    {
        return [
            'module ACL tabs' => ['/acl/acltab'],
            'module ACL' => ['/acl/acl'],
            'advanced module ACL' => ['/acl/index'],
        ];
    }

    #[Test]
    #[DataProvider('modulePageProvider')]
    public function aFrontOfficeUserCannotOpenTheModuleAclEditor(string $path): void
    {
        [$http] = $this->signInAs('Front', self::FRONT_OFFICE);

        $response = $http->get($this->baseUrl . self::MODULES . $path . '?module_id=' . $this->moduleId());

        $this->assertSame(403, $response->getStatusCode(), (string)$response->getBody());
    }

    /**
     * Each request the module ACL editor sends. The module id and its top-level section are filled
     * in by the test.
     *
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function moduleAjaxProvider(): array
    {
        return [
            'save' => [[
                'ajax_mode' => 'save_acl', 'selected_module' => '0-{module}',
                'allowed_users' => '["li_user_group_allowed_1-0"]', 'denied_users' => '[]',
            ]],
            'advanced save' => [[
                'ajax_mode' => 'save_acl_advanced', 'module_id' => '{module}', 'acl_data' => '{"allowed":{"{module}":["1"]},"denied":{}}',
            ]],
            'add section' => [[
                'ajax_mode' => 'save_sections_by_module', 'mod_id' => '{module}', 'parent_id' => '',
                'section_identifier' => 'fixturesection', 'section_name' => 'Fixture section',
            ]],
            'list allowed and denied' => [['ajax_mode' => 'rebuild', 'selected_module' => '0-{module}']],
            'list sections' => [['ajax_mode' => 'get_sections_by_module', 'module_id' => '{module}']],
        ];
    }

    /**
     * @param array<string, string> $fields
     */
    #[Test]
    #[DataProvider('moduleAjaxProvider')]
    public function aFrontOfficeUserCannotUseTheModuleAclEditorRequests(array $fields): void
    {
        $before = $this->moduleAclState();
        [$http, $token] = $this->signInAs('Front', self::FRONT_OFFICE);
        $fields = array_map(fn(string $value): string => str_replace('{module}', $this->moduleId(), $value), $fields);

        $response = $this->moduleAjax($http, $fields + ['csrf_token_form' => $token]);

        $this->assertSame(403, $response->getStatusCode(), (string)$response->getBody());
        $this->assertSame($before, $this->moduleAclState());
    }

    /**
     * Each page with something only it shows; the two pages that send requests also have the form
     * token for them.
     *
     * @return array<string, array{string, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function administratorModulePageProvider(): array
    {
        return [
            'module ACL tabs' => ['/acl/acltab', 'id="general_acl"', false],
            'module ACL' => ['/acl/acl', 'id="table_acl"', true],
            'advanced module ACL' => ['/acl/index', 'id="add_component_mod_id"', true],
        ];
    }

    #[Test]
    #[DataProvider('administratorModulePageProvider')]
    public function anAdministratorOpensTheModuleAclEditor(string $path, string $marker, bool $sendsRequests): void
    {
        [$admin] = $this->signInAsAdmin();

        $response = $admin->get($this->baseUrl . self::MODULES . $path . '?module_id=' . $this->moduleId());

        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $this->assertStringContainsString($marker, (string)$response->getBody());
        if ($sendsRequests) {
            $this->assertStringContainsString('window.csrfTokenForm', (string)$response->getBody());
        }
    }

    #[Test]
    public function aModuleAclSaveWithoutTheFormTokenIsRefused(): void
    {
        $before = $this->moduleAclState();
        [$admin] = $this->signInAsAdmin();
        $nobody = ['group_allowed' => [], 'group_denied' => [], 'user_allowed' => [], 'user_denied' => []];

        $response = $this->moduleAjax($admin, $this->saveSectionFields($nobody));

        $this->assertSame(403, $response->getStatusCode(), (string)$response->getBody());
        $this->assertSame($before, $this->moduleAclState());
    }

    #[Test]
    public function anAdministratorSavesTheModuleAcl(): void
    {
        $before = $this->moduleAclState();
        $sectionAcl = $this->topSectionAcl();
        [$admin, $token] = $this->signInAsAdmin();
        // The root group (OpenEMR Users), which users are not members of directly.
        $added = $sectionAcl;
        $added['group_allowed'] = array_values(array_unique([...$sectionAcl['group_allowed'], '10']));

        try {
            $saved = $this->moduleAjax($admin, $this->saveSectionFields($added) + ['csrf_token_form' => $token]);
            $changed = $this->topSectionAcl();
        } finally {
            $restored = $this->moduleAjax($admin, $this->saveSectionFields($sectionAcl) + ['csrf_token_form' => $token]);
        }

        $this->assertSame(200, $saved->getStatusCode(), (string)$saved->getBody());
        $this->assertEqualsCanonicalizing($added['group_allowed'], $changed['group_allowed']);
        $this->assertSame(200, $restored->getStatusCode(), (string)$restored->getBody());
        $this->assertSame($before, $this->moduleAclState());
    }

    #[Test]
    public function aViewerOfTheAclCanListIt(): void
    {
        [$http, $token] = $this->signInAs('Viewer', '', 'view', [self::ACL_ADMINISTRATION]);

        $membership = $this->aclAdmin($http, $token, ['control' => 'membership', 'action' => 'list', 'name' => self::$users['Viewer']]);
        $groups = $this->aclAdmin($http, $token, ['control' => 'acl', 'action' => 'list']);

        $this->assertSame([self::$userGroups['Viewer']], self::activeGroups($membership));
        $this->assertStringContainsString('<value>' . self::$userGroups['Viewer'] . '</value>', $groups);
        $this->assertStringNotContainsString('<error>', $groups);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function advancedAclPageProvider(): array
    {
        return [
            'about' => ['/gacl/admin/about.php'],
            'acl admin' => ['/gacl/admin/acl_admin.php'],
            'acl debug' => ['/gacl/admin/acl_debug.php'],
            'acl list' => ['/gacl/admin/acl_list.php'],
            'acl test' => ['/gacl/admin/acl_test.php'],
            'acl test 2' => ['/gacl/admin/acl_test2.php'],
            'acl test 3' => ['/gacl/admin/acl_test3.php'],
            'assign group' => ['/gacl/admin/assign_group.php'],
            'edit group' => ['/gacl/admin/edit_group.php'],
            'edit object sections' => ['/gacl/admin/edit_object_sections.php'],
            'edit objects' => ['/gacl/admin/edit_objects.php'],
            'group admin' => ['/gacl/admin/group_admin.php'],
            'object search' => ['/gacl/admin/object_search.php'],
        ];
    }

    #[Test]
    #[DataProvider('advancedAclPageProvider')]
    public function aViewerOfTheAclCannotOpenTheAdvancedAclPages(string $path): void
    {
        [$http] = $this->signInAs('Viewer', '', 'view', [self::ACL_ADMINISTRATION]);

        $response = $http->get($this->baseUrl . $path);

        $this->assertSame(403, $response->getStatusCode(), (string)$response->getBody());
    }

    #[Test]
    public function aWriterOfTheAclOpensTheAdvancedAclPages(): void
    {
        [$http] = $this->signInAs('Writer', '', 'write', [self::ACL_ADMINISTRATION]);

        $response = $http->get($this->baseUrl . '/gacl/admin/group_admin.php?group_type=aro');

        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $this->assertStringContainsString('group_admin.php', (string)$response->getBody());
    }

    #[Test]
    public function onlyAWriterOfTheAclSeesTheAdvancedAclLink(): void
    {
        [$viewer] = $this->signInAs('Viewer', '', 'view', [self::ACL_ADMINISTRATION]);
        [$writer] = $this->signInAs('Writer', '', 'write', [self::ACL_ADMINISTRATION]);

        $viewerPage = $viewer->get($this->baseUrl . '/interface/usergroup/adminacl.php');
        $writerPage = $writer->get($this->baseUrl . '/interface/usergroup/adminacl.php');

        $this->assertSame(200, $viewerPage->getStatusCode(), (string)$viewerPage->getBody());
        $this->assertStringNotContainsString('gacl/admin/acl_admin.php', (string)$viewerPage->getBody());
        $this->assertSame(200, $writerPage->getStatusCode(), (string)$writerPage->getBody());
        $this->assertStringContainsString('gacl/admin/acl_admin.php', (string)$writerPage->getBody());
    }

    /**
     * A group admin adds once per run for the viewer to try to change, so that the viewer's own
     * group and membership stay as they are.
     */
    private function targetGroup(): string
    {
        if (self::$targetGroup === null) {
            [$admin, $token] = $this->signInAsAdmin();
            $title = 'Fixture ' . self::letters();
            $this->addGroup($admin, $token, $title, 'view', [self::PRACTICE_SETTINGS]);
            self::$targetGroup = $title;
        }
        return self::$targetGroup;
    }

    /**
     * Each change the ACL administration page makes, to the Front Office user's memberships, to the
     * groups, or to the permissions of a group the test adds. The names and the ids of the
     * permissions named in a selection are filled in by the test.
     *
     * @return array<string, array{array<string, string|list<string>>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function aclChangeProvider(): array
    {
        return [
            'add a membership' => [['control' => 'membership', 'action' => 'add', 'name' => '{user}', 'selection' => [self::ACCOUNTING]]],
            'remove a membership' => [['control' => 'membership', 'action' => 'remove', 'name' => '{user}', 'selection' => [self::FRONT_OFFICE]]],
            'add a group' => [[
                'control' => 'acl', 'action' => 'add', 'title' => '{new group}', 'identifier' => '{new identifier}',
                'return_value' => 'view', 'description' => 'Fixture group',
            ]],
            'remove a group' => [['control' => 'acl', 'action' => 'remove', 'title' => '{group}', 'return_value' => 'view']],
            'add a permission' => [[
                'control' => 'aco', 'action' => 'add', 'name' => '{group}', 'return_value' => 'view', 'selection' => ['{' . self::CALENDAR_SETTINGS . '}'],
            ]],
            'remove a permission' => [[
                'control' => 'aco', 'action' => 'remove', 'name' => '{group}', 'return_value' => 'view', 'selection' => ['{' . self::PRACTICE_SETTINGS . '}'],
            ]],
        ];
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    #[Test]
    #[DataProvider('aclChangeProvider')]
    public function aViewerOfTheAclCannotChangeIt(array $fields): void
    {
        $this->signInAs('Front', self::FRONT_OFFICE);
        $username = self::$users['Front'];
        $group = $this->targetGroup();
        [$http, $token] = $this->signInAs('Viewer', '', 'view', [self::ACL_ADMINISTRATION]);
        [$admin, $adminToken] = $this->signInAsAdmin();
        $newGroup = 'Fixture ' . self::letters();
        $fill = fn(string $value): string => match ($value) {
            '{user}' => $username,
            '{group}' => $group,
            '{new group}' => $newGroup,
            '{new identifier}' => str_replace(' ', '', strtolower($newGroup)),
            '{' . self::CALENDAR_SETTINGS . '}' => $this->acoId($admin, $adminToken, $group, 'view', self::CALENDAR_SETTINGS),
            '{' . self::PRACTICE_SETTINGS . '}' => $this->acoId($admin, $adminToken, $group, 'view', self::PRACTICE_SETTINGS),
            default => $value,
        };
        $fields = array_map(
            static fn(string|array $value): string|array => is_array($value) ? array_map($fill, $value) : $fill($value),
            $fields,
        );
        if ($fields['control'] === 'acl' && $fields['action'] === 'add') {
            // Removed afterwards in case the request is not refused.
            self::$groups[] = [$newGroup, 'view'];
        }
        $before = $this->aclAdministrationState($username, $group, 'view');

        $response = $this->aclAdmin($http, $token, $fields);

        $this->assertStringContainsString('<error>' . self::NOT_AUTHORIZED . '</error>', $response);
        $this->assertSame($before, $this->aclAdministrationState($username, $group, 'view'));
    }

    #[Test]
    public function aWriterOfTheAclChangesAMembership(): void
    {
        [$http, $token] = $this->signInAs('Writer', '', 'write', [self::ACL_ADMINISTRATION]);
        $username = self::$users['Writer'];
        $group = self::$userGroups['Writer'];
        $before = $this->aclAdministrationState($username, $group, 'write');

        $added = $this->aclAdmin($http, $token, ['control' => 'membership', 'action' => 'add', 'name' => $username, 'selection' => [self::FRONT_OFFICE]]);
        $removed = $this->aclAdmin($http, $token, ['control' => 'membership', 'action' => 'remove', 'name' => $username, 'selection' => [self::FRONT_OFFICE]]);

        $this->assertEqualsCanonicalizing([$group, self::FRONT_OFFICE], self::activeGroups($added));
        $this->assertSame([$group], self::activeGroups($removed));
        $this->assertSame($before, $this->aclAdministrationState($username, $group, 'write'));
    }
}
