<?php

/**
 * portal/import_template.php answers a request it refuses with an error status.
 *
 * The template pages choose between a success and an error message by the
 * status, so a refusal sent as HTTP 200 looks like a success.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use Composer\Pcre\Preg;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class PortalTemplateErrorStatusTest extends TestCase
{
    private const PROFILE = 'template-error-status-test';
    private const SAVED_TEMPLATE_ID = 999999999;

    private string $baseUrl = '';
    private Client $http;
    /** The portal setting to restore, or null when it had no row. */
    private ?string $portalEnabled = null;
    private bool $portalSettingChanged = false;
    /** @var list<mixed> ids of the profiles that were active before the test */
    private array $activeProfiles = [];

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        $this->http = new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'timeout' => 30,
        ]);
        if ($this->http->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The portal template test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }

        // The portal is off by default on a fresh install.
        $value = QueryUtils::fetchSingleValue(
            "SELECT `gl_value` FROM `globals` WHERE `gl_name` = 'portal_onsite_two_enable' AND `gl_index` = 0",
            'gl_value'
        );
        $this->portalEnabled = is_string($value) ? $value : null;
        $this->portalSettingChanged = true;
        $this->setPortalEnabled('1');

        $this->activeProfiles = QueryUtils::fetchTableColumn(
            'SELECT `id` FROM `document_template_profiles` WHERE `template_id` = 0 AND `active` = 1',
            'id'
        );
        $this->addProfileRow(0);
        $this->addProfileRow(self::SAVED_TEMPLATE_ID);

        $this->http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $this->http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
    }

    protected function tearDown(): void
    {
        if (!$this->portalSettingChanged) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM `document_template_profiles` WHERE `profile` = ?',
            [self::PROFILE]
        );
        foreach ($this->activeProfiles as $id) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE `document_template_profiles` SET `active` = 1 WHERE `id` = ?',
                [$id]
            );
        }
        if ($this->portalEnabled === null) {
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM `globals` WHERE `gl_name` = 'portal_onsite_two_enable' AND `gl_index` = 0"
            );
        } else {
            $this->setPortalEnabled($this->portalEnabled);
        }
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedRequestProvider(): array
    {
        return [
            'PDF without a template' => [['mode' => 'getPdf', 'docid' => ''], 'Invalid File'],
            'content without a template' => [['mode' => 'get', 'docid' => ''], 'Invalid File'],
            'editor without a template' => [['mode' => 'editor_render_html', 'docid' => ''], 'Invalid File'],
            'sending to nobody' => [['mode' => 'send', 'docid' => ''], 'Invalid Request'],
            'sending no templates' => [
                ['mode' => 'send', 'docid' => '["0"]', 'checked' => '[]', 'category' => ''],
                'Error. Problem sending one or more templates.',
            ],
            'sending to something that is not a list' => [
                ['mode' => 'send', 'docid' => '5', 'checked' => '["1"]', 'category' => ''],
                'Error. Problem sending one or more templates.',
            ],
            'activating a profile without a name' => [['mode' => 'send_profiles', 'checked' => '[null]'], 'Invalid Request'],
            'activating no list of profiles' => [['mode' => 'send_profiles'], 'Invalid Request'],
            'activating a malformed list of profiles' => [['mode' => 'send_profiles', 'checked' => '["'], 'Invalid Request'],
            'activating an object instead of a list' => [['mode' => 'send_profiles', 'checked' => '{}'], 'Invalid Request'],
            'moving no template' => [['mode' => 'update_category', 'docid' => ''], 'Invalid Request Parameters'],
            'deleting no template' => [['mode' => 'delete', 'docid' => ''], 'Invalid File'],
        ];
    }

    /**
     * @param array<string, string> $fields
     */
    #[Test]
    #[DataProvider('refusedRequestProvider')]
    public function aRefusedRequestIsAnError(array $fields, string $message): void
    {
        $subject = $fields['mode'] === 'delete' ? 'delete' : 'send';

        $response = $this->post($fields + ['csrf_token_form' => $this->managerToken($subject)]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame($message, (string) $response->getBody());
        $this->assertSame(1, $this->countProfileRows('`template_id` = 0 AND `active` = 1'), 'the profile stays active');
    }

    #[Test]
    #[TestWith(['[{'], 'not JSON')]
    #[TestWith(['{}'], 'an object')]
    #[TestWith([''], 'nothing')]
    #[TestWith(['[null]'], 'an empty entry')]
    #[TestWith(['[{"profile": "template-error-status-test", "form": []}]'], 'an entry without a template')]
    public function aMalformedProfileListLeavesTheSavedProfiles(string $profiles): void
    {
        $response = $this->post(['mode' => 'save_profiles', 'profiles' => $profiles, 'csrf_token_form' => $this->profileToken()]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(1, $this->countProfileRows('`template_id` > 0'), 'the saved profile is still there');
    }

    #[Test]
    public function activatingAProfileSucceeds(): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `document_template_profiles` SET `active` = 0 WHERE `profile` = ?',
            [self::PROFILE]
        );

        $response = $this->post([
            'mode' => 'send_profiles',
            'checked' => '["' . self::PROFILE . '"]',
            'csrf_token_form' => $this->managerToken('send'),
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $this->countProfileRows('`template_id` = 0 AND `active` = 1'), 'the profile is active');
    }

    #[Test]
    public function untickingEveryProfileSucceeds(): void
    {
        $response = $this->post(['mode' => 'send_profiles', 'checked' => '[]', 'csrf_token_form' => $this->managerToken('send')]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('Error', (string) $response->getBody());
        $this->assertSame(0, $this->countProfileRows('`template_id` = 0 AND `active` = 1'), 'the profile is no longer active');
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(array $fields): ResponseInterface
    {
        return $this->http->post($this->baseUrl . '/portal/import_template.php', ['form_params' => $fields]);
    }

    /** The template page's token for sending or for deleting. */
    private function managerToken(string $action): string
    {
        $page = (string) $this->http->get($this->baseUrl . '/portal/import_template_ui.php')->getBody();
        $pattern = $action === 'delete'
            ? '/handleTemplate\(id, \'delete\', \'\', false, template, "([0-9a-f]+)"\)/'
            : '/csrf_token_form\', "([0-9a-f]+)"/';
        return $this->tokenIn($page, $pattern);
    }

    /** The profile dialog's token. */
    private function profileToken(): string
    {
        $page = (string) $this->http->get($this->baseUrl . '/portal/import_template.php?mode=render_profile')->getBody();
        return $this->tokenIn($page, '/csrf_token_form\', "([0-9a-f]+)"/');
    }

    /**
     * @param non-empty-string $pattern
     */
    private function tokenIn(string $page, string $pattern): string
    {
        $this->assertTrue(Preg::isMatch($pattern, $page, $match), 'the page prints its token');
        return $match[1] ?? '';
    }

    private function setPortalEnabled(string $value): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `globals` (`gl_name`, `gl_index`, `gl_value`) VALUES ('portal_onsite_two_enable', 0, ?)"
                . ' ON DUPLICATE KEY UPDATE `gl_value` = VALUES(`gl_value`)',
            [$value]
        );
    }

    private function addProfileRow(int $templateId): void
    {
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO `document_template_profiles`
            (
                `template_id`,
                `profile`,
                `template_name`,
                `category`,
                `member_of`,
                `active`,
                `event_trigger`, `period`, `notify_trigger`, `notify_period`
            )
            VALUES (?, ?, '', '', '', 1, '', 0, '', 0)
            SQL,
            [$templateId, self::PROFILE]
        );
    }

    /**
     * @param literal-string $condition
     */
    private function countProfileRows(string $condition): int
    {
        return count(QueryUtils::fetchTableColumn(
            'SELECT `id` FROM `document_template_profiles` WHERE `profile` = ? AND ' . $condition,
            'id',
            [self::PROFILE]
        ));
    }
}
