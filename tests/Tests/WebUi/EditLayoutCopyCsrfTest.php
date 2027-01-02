<?php

/**
 * Copying layout fields requires the session token and a real target group.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): admin creates two
 * throwaway LBF layouts, adds one group to each, and adds one field to the
 * source group. LBF layouts store values in lbf_data, so adding or deleting
 * those fields does not alter a table. Teardown deletes the fields and the
 * added groups, then deletes each layout by posting deletegroup with an empty
 * deletegroupid, the same way DashboardFragmentPermissionTest removes its LBF
 * layout.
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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;

use function Symfony\Component\String\u;

final class EditLayoutCopyCsrfTest extends TestCase
{
    private const EDIT_LAYOUT = '/interface/super/edit_layout.php';
    private const EDIT_PROPS = '/interface/super/edit_layout_props.php';
    private const INVALID_TARGET = 'Invalid target layout or group.';

    private static string $sourceLayout = '';
    private static string $targetLayout = '';
    private static string $sourceGroup = '';
    private static string $targetGroup = '';
    private static string $fieldId = '';
    private static bool $fixtureReady = false;

    /** @var list<string> */
    private static array $createdLayouts = [];

    private string $baseUrl = '';
    private ?Client $http = null;
    private string $token = '';

    protected function setUp(): void
    {
        if (self::env('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            // @codeCoverageIgnoreStart
            // Defensive — no webui job sets this variable.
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
            // Defensive — the webui jobs that run this test sit behind Apache or nginx, which
            // always send a Server header.
            $message = 'The layout copy CSRF test needs a real webserver (Apache/nginx)';
            if (self::env('CI') !== null) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }

        $this->signIn();
        if (!self::$fixtureReady) {
            $this->createFixture();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$createdLayouts === []) {
            return;
        }
        $baseUrl = self::env('OPENEMR_BASE_URL_API') ?: 'https://localhost';
        [$admin, $token] = self::signInAdmin($baseUrl);
        foreach (array_values(array_unique(self::$createdLayouts)) as $layoutId) {
            if ($layoutId === '') {
                continue;
            }
            if (self::$fieldId !== '') {
                self::postLayoutAs($admin, $baseUrl, $layoutId, [
                    'csrf_token_form' => $token,
                    'formaction' => 'deletefields',
                    'selectedfields' => self::$fieldId,
                ]);
            }
            foreach (self::groupIdsAs($admin, $baseUrl, $layoutId) as $groupId) {
                self::postLayoutAs($admin, $baseUrl, $layoutId, [
                    'csrf_token_form' => $token,
                    'formaction' => 'deletegroup',
                    'deletegroupid' => $groupId,
                ]);
            }
            // Empty deletegroupid removes the layout's root group row, which is the layout itself.
            self::postLayoutAs($admin, $baseUrl, $layoutId, [
                'csrf_token_form' => $token,
                'formaction' => 'deletegroup',
                'deletegroupid' => '',
            ]);
        }
        self::$sourceLayout = '';
        self::$targetLayout = '';
        self::$sourceGroup = '';
        self::$targetGroup = '';
        self::$fieldId = '';
        self::$createdLayouts = [];
        self::$fixtureReady = false;
    }

    /**
     * Signs admin in on a fresh client and returns that client with the session token.
     *
     * @return array{Client, string}
     */
    private static function signInAdmin(string $baseUrl): array
    {
        $admin = new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => true,
            'timeout' => 30,
        ]);
        $admin->get($baseUrl . '/interface/login/login.php?site=default');
        $main = $admin->post($baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $token = u((string) $main->getBody())->match('/var csrf_token_js = "([0-9a-f]+)"/')[1] ?? null;
        self::assertIsString($token, 'admin signed in for cleanup');
        return [$admin, $token];
    }

    /**
     * XPath for an input whose name ends with the suffix.
     *
     * The CSS filter needs symfony/css-selector, which this project does not require.
     */
    private static function inputEndingWith(string $suffix): string
    {
        return './/input[substring(@name, string-length(@name) - ' . (strlen($suffix) - 1) . ') = "' . $suffix . '"]';
    }

    /**
     * @return list<string>
     */
    private static function groupIdsAs(Client $admin, string $baseUrl, string $layoutId): array
    {
        $response = $admin->get($baseUrl . self::EDIT_LAYOUT, [
            'query' => ['layout_id' => $layoutId],
        ]);
        $page = new Crawler((string) $response->getBody());
        $ids = [];
        foreach ($page->filterXPath('.//select[@name="newgroupparent"]/option') as $node) {
            $value = $node->attributes?->getNamedItem('value')?->nodeValue;
            if (is_string($value) && $value !== '') {
                $ids[] = $value;
            }
        }
        return $ids;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function postLayoutAs(Client $admin, string $baseUrl, string $layoutId, array $fields): void
    {
        $admin->post($baseUrl . self::EDIT_LAYOUT, [
            'query' => ['layout_id' => $layoutId],
            'form_params' => $fields + ['layout_id' => $layoutId],
        ]);
    }

    /**
     * Reads an environment variable, with null for one that is not set.
     */
    private static function env(string $name): ?string
    {
        $value = getenv($name, true);
        return is_string($value) ? $value : null;
    }

    private function client(): Client
    {
        $this->assertInstanceOf(Client::class, $this->http);
        return $this->http;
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

    private function createFixture(): void
    {
        $suffix = bin2hex(random_bytes(3));
        self::$sourceLayout = 'LBFcpysrc' . $suffix;
        self::$targetLayout = 'LBFcpydst' . $suffix;
        self::$createdLayouts[] = self::$sourceLayout;
        self::$createdLayouts[] = self::$targetLayout;
        self::$fieldId = 'cpyfld' . $suffix;
        $this->createLayout(self::$sourceLayout, 'Copy source ' . $suffix);
        $this->createLayout(self::$targetLayout, 'Copy target ' . $suffix);
        self::$sourceGroup = $this->addGroup(self::$sourceLayout, 'Source group');
        self::$targetGroup = $this->addGroup(self::$targetLayout, 'Target group');
        $this->addField(self::$sourceLayout, self::$sourceGroup, self::$fieldId);
        $this->assertContains(self::$fieldId, $this->fieldIds(self::$sourceLayout), 'source field added');
        $this->assertNotContains(self::$fieldId, $this->fieldIds(self::$targetLayout), 'target starts without the field');
        self::$fixtureReady = true;
    }

    private function createLayout(string $layoutId, string $title): void
    {
        $response = $this->client()->post($this->baseUrl . self::EDIT_PROPS, ['form_params' => [
            'csrf_token_form' => $this->token,
            'form_submit' => 'Submit',
            'form_form_id' => $layoutId,
            'form_title' => $title,
            'form_subtitle' => '',
            'form_mapping' => 'Clinical',
            'form_seq' => '0',
            'form_activity' => '1',
            'form_repeats' => '0',
            'form_columns' => '4',
            'form_size' => '9',
            'form_issue' => '',
            'form_aco' => '',
        ]]);
        $this->assertSame(200, $response->getStatusCode(), 'layout properties saved');
        $page = $this->layoutPage($layoutId);
        $this->assertStringContainsString($layoutId, $page, 'layout created');
    }

    private function addGroup(string $layoutId, string $name): string
    {
        $before = $this->groupIds($layoutId);
        $response = $this->postLayout($layoutId, [
            'csrf_token_form' => $this->token,
            'formaction' => 'addgroup',
            'newgroupparent' => '',
            'newgroupname' => $name,
        ]);
        $this->assertSame(200, $response->getStatusCode(), 'group added');
        $added = array_values(array_diff($this->groupIds($layoutId), $before));
        $this->assertCount(1, $added, 'one group added');
        $this->assertNotSame('', $added[0]);
        return $added[0];
    }

    private function addField(string $layoutId, string $groupId, string $fieldId): void
    {
        $response = $this->postLayout($layoutId, [
            'csrf_token_form' => $this->token,
            'formaction' => 'addfield',
            'newfieldgroupid' => $groupId,
            'newsource' => 'F',
            'newid' => $fieldId,
            'newtitle' => 'Copy field',
            'newseq' => '1',
            'newuor' => '1',
            'newdatatype' => '2',
            'newlengthWidth' => '10',
            'newlengthHeight' => '0',
            'newtitlecols' => '1',
            'newdatacols' => '1',
            'newdefault' => '',
            'newcodes' => '',
            'newdesc' => '',
            'newmaxSize' => '0',
            'newlistid' => '',
            'newbackuplistid' => '',
        ]);
        $this->assertSame(200, $response->getStatusCode(), 'field added');
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function postLayout(string $layoutId, array $fields): ResponseInterface
    {
        return $this->client()->post($this->baseUrl . self::EDIT_LAYOUT, [
            'query' => ['layout_id' => $layoutId],
            'form_params' => $fields + ['layout_id' => $layoutId],
        ]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function postCopy(array $fields): ResponseInterface
    {
        return $this->postLayout(self::$sourceLayout, $fields + [
            'formaction' => 'copytolayout',
        ]);
    }

    private function layoutPage(string $layoutId): string
    {
        $response = $this->client()->get($this->baseUrl . self::EDIT_LAYOUT, [
            'query' => ['layout_id' => $layoutId],
        ]);
        $this->assertSame(200, $response->getStatusCode(), 'layout editor opened');
        return (string) $response->getBody();
    }

    /**
     * @return list<string>
     */
    private function fieldIds(string $layoutId): array
    {
        $page = new Crawler($this->layoutPage($layoutId));
        $ids = [];
        foreach ($page->filterXPath(self::inputEndingWith('[originalid]')) as $node) {
            $value = $node->attributes?->getNamedItem('value')?->nodeValue;
            if (is_string($value) && $value !== '') {
                $ids[] = $value;
            }
        }
        return $ids;
    }

    /**
     * @return list<string>
     */
    private function groupIds(string $layoutId): array
    {
        $page = new Crawler($this->layoutPage($layoutId));
        $ids = [];
        foreach ($page->filterXPath('.//select[@name="newgroupparent"]/option') as $node) {
            $value = $node->attributes?->getNamedItem('value')?->nodeValue;
            if (is_string($value) && $value !== '') {
                $ids[] = $value;
            }
        }
        return $ids;
    }

    private function fieldGroup(string $layoutId, string $fieldId): ?string
    {
        $page = new Crawler($this->layoutPage($layoutId));
        foreach ($page->filterXPath('.//tr') as $row) {
            $crawler = new Crawler($row);
            $original = $crawler->filterXPath(self::inputEndingWith('[originalid]'));
            if ($original->count() === 0) {
                continue;
            }
            if ($original->attr('value') !== $fieldId) {
                continue;
            }
            $group = $crawler->filterXPath(self::inputEndingWith('[group]'));
            return $group->count() > 0 ? $group->attr('value') : null;
        }
        return null;
    }

    /**
     * @param list<string> $before
     */
    private function assertDestinationUnchanged(string $context, array $before): void
    {
        $this->assertSame($before, $this->fieldIds(self::$targetLayout), $context);
        $this->assertNotContains(self::$fieldId, $before, $context . ' (fixture already copied)');
    }

    #[Test]
    public function aCopyWithoutTheTokenIsRefused(): void
    {
        $before = $this->fieldIds(self::$targetLayout);
        $response = $this->postCopy([
            'targetlayout' => self::$targetLayout,
            'targetgroup' => self::$targetGroup,
            'selectedfields' => self::$fieldId,
        ]);
        $body = (string) $response->getBody();
        $this->assertSame(403, $response->getStatusCode(), 'missing token: ' . $body);
        $this->assertStringContainsString('Authentication Error', $body);
        $this->assertDestinationUnchanged('missing token copied nothing', $before);
    }

    #[Test]
    public function aCopyWithAnInvalidTokenIsRefused(): void
    {
        $before = $this->fieldIds(self::$targetLayout);
        $response = $this->postCopy([
            'csrf_token_form' => str_repeat('0', 40),
            'targetlayout' => self::$targetLayout,
            'targetgroup' => self::$targetGroup,
            'selectedfields' => self::$fieldId,
        ]);
        $body = (string) $response->getBody();
        $this->assertSame(403, $response->getStatusCode(), 'invalid token: ' . $body);
        $this->assertStringContainsString('Authentication Error', $body);
        $this->assertDestinationUnchanged('invalid token copied nothing', $before);
    }

    #[Test]
    public function anInvalidTargetLayoutShowsTheErrorAndCopiesNothing(): void
    {
        $before = $this->fieldIds(self::$targetLayout);
        $response = $this->postCopy([
            'csrf_token_form' => $this->token,
            'targetlayout' => 'LBFmissingtarget',
            'targetgroup' => self::$targetGroup,
            'selectedfields' => self::$fieldId,
        ]);
        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), 'invalid layout: ' . $body);
        $this->assertStringContainsString(self::INVALID_TARGET, $body);
        $this->assertStringContainsString('layout-save-error', $body);
        $this->assertDestinationUnchanged('invalid layout copied nothing', $before);
    }

    #[Test]
    public function anInvalidTargetGroupShowsTheErrorAndCopiesNothing(): void
    {
        $before = $this->fieldIds(self::$targetLayout);
        $response = $this->postCopy([
            'csrf_token_form' => $this->token,
            'targetlayout' => self::$targetLayout,
            'targetgroup' => 'zz',
            'selectedfields' => self::$fieldId,
        ]);
        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), 'invalid group: ' . $body);
        $this->assertStringContainsString(self::INVALID_TARGET, $body);
        $this->assertStringContainsString('layout-save-error', $body);
        $this->assertDestinationUnchanged('invalid group copied nothing', $before);
    }

    #[Test]
    public function arrayTargetInputsDoNotReturnAServerError(): void
    {
        foreach (['targetlayout', 'targetgroup'] as $field) {
            $fields = [
                'csrf_token_form' => $this->token,
                'targetlayout' => self::$targetLayout,
                'targetgroup' => self::$targetGroup,
                'selectedfields' => self::$fieldId,
            ];
            $fields[$field] = ['x'];
            $before = $this->fieldIds(self::$targetLayout);
            $response = $this->postCopy($fields);
            $body = (string) $response->getBody();
            $this->assertSame(200, $response->getStatusCode(), $field . ' array: ' . $body);
            $this->assertStringContainsString(self::INVALID_TARGET, $body);
            $this->assertDestinationUnchanged($field . ' array copied nothing', $before);
        }
    }

    #[Test]
    public function anArraySelectedFieldsValueDoesNotReturnAServerError(): void
    {
        $before = $this->fieldIds(self::$targetLayout);
        $response = $this->postCopy([
            'csrf_token_form' => $this->token,
            'targetlayout' => self::$targetLayout,
            'targetgroup' => self::$targetGroup,
            'selectedfields' => [self::$fieldId],
        ]);
        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), 'selectedfields array: ' . $body);
        $this->assertStringNotContainsString('layout-save-error', $body);
        $this->assertDestinationUnchanged('selectedfields array copied nothing', $before);
    }

    #[Test]
    public function aValidCopyPlacesTheFieldInTheTargetGroup(): void
    {
        $response = $this->postCopy([
            'csrf_token_form' => $this->token,
            'targetlayout' => self::$targetLayout,
            'targetgroup' => self::$targetGroup,
            'selectedfields' => self::$fieldId,
        ]);
        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), 'valid copy: ' . $body);
        $this->assertStringNotContainsString(self::INVALID_TARGET, $body);
        try {
            $this->assertContains(self::$fieldId, $this->fieldIds(self::$targetLayout), 'field copied');
            $this->assertSame(self::$targetGroup, $this->fieldGroup(self::$targetLayout, self::$fieldId), 'field is in the target group');
            $this->assertContains(self::$fieldId, $this->fieldIds(self::$sourceLayout), 'source field remains');
        } finally {
            $this->postLayout(self::$targetLayout, [
                'csrf_token_form' => $this->token,
                'formaction' => 'deletefields',
                'selectedfields' => self::$fieldId,
            ]);
        }
        $this->assertNotContains(self::$fieldId, $this->fieldIds(self::$targetLayout), 'copied field removed so later tests start clean');
    }
}
