<?php

/**
 * OAuth sign-ins refuse a user who must change their password.
 *
 * An administrator's reset leaves a temporary password with the
 * force_new_password flag set. The web sign-in holds such a user at
 * Change Password; these tests check that the OAuth password grant and
 * the authorization-code sign-in page don't hand out tokens for it
 * either.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Tests\Support\OAuth2\DcrClient;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

final class ForcedPasswordChangeOAuthTest extends TestCase
{
    private const REDIRECT_URI = 'https://client.example/cb';

    private string $baseUrl;
    private int|string|null $adminUserId = null;
    private int|string|null $originalForceNewPassword = null;
    /** @var array<string, ?string> each global this test wrote, with its original value, or null where the row didn't exist */
    private array $originalGlobals = [];
    /** @var list<string> */
    private array $clientsToRemove = [];

    protected function setUp(): void
    {
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';

        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $probe = $this->buildClient()->get($this->baseUrl . '/');
        if ($probe->getHeaderLine('Server') === '') {
            $message = 'OAuth flow requires a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            // @codeCoverageIgnoreStart
            // Defensive — a webserver without a Server header is not exercised in normal CI.
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }

        $sql = <<<'SQL'
            SELECT
                `users_secure`.`id`,
                `users_secure`.`force_new_password`
            FROM `users_secure`
            JOIN `users` ON `users`.`id` = `users_secure`.`id`
            WHERE `users_secure`.`username` = 'admin' AND `users`.`active` = 1
            SQL;
        $row = QueryUtils::querySingleRow($sql);
        $id = is_array($row) ? ($row['id'] ?? null) : null;
        $flag = is_array($row) ? ($row['force_new_password'] ?? null) : null;
        if ((!is_int($id) && !is_string($id)) || (!is_int($flag) && !is_string($flag))) {
            // @codeCoverageIgnoreStart
            // Defensive — CI always installs the admin user.
            $this->markTestSkipped('admin user not present in this test environment');
            // @codeCoverageIgnoreEnd
        }
        $this->adminUserId = $id;
        $this->originalForceNewPassword = $flag;

        $this->setGlobal('site_addr_oath', $this->baseUrl);
        $this->setGlobal('oauth_password_grant', '3');
        QueryUtils::sqlStatementThrowException(
            'UPDATE `users_secure` SET `force_new_password` = 1 WHERE `id` = ?',
            [$this->adminUserId]
        );
    }

    protected function tearDown(): void
    {
        if ($this->adminUserId !== null && $this->originalForceNewPassword !== null) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE `users_secure` SET `force_new_password` = ? WHERE `id` = ?',
                [$this->originalForceNewPassword, $this->adminUserId]
            );
        }
        foreach ($this->clientsToRemove as $clientId) {
            DcrClient::remove($clientId);
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `oauth_trusted_user` WHERE `client_id` = ?',
                [$clientId]
            );
        }
        foreach ($this->originalGlobals as $name => $value) {
            if ($value === null) {
                QueryUtils::sqlStatementThrowException('DELETE FROM `globals` WHERE `gl_name` = ?', [$name]);
            } else {
                QueryUtils::sqlStatementThrowException(
                    'UPDATE `globals` SET `gl_value` = ? WHERE `gl_name` = ?',
                    [$value, $name]
                );
            }
        }
    }

    #[Test]
    public function testPasswordGrantRefusesAUserWhoMustChangeTheirPassword(): void
    {
        [$clientId, $clientSecret] = DcrClient::registerConfidential(
            $this->baseUrl,
            'ForcedPasswordChangeOAuthTest-' . bin2hex(random_bytes(3)),
            'openid api:oemr',
            'password',
        );
        $this->clientsToRemove[] = $clientId;

        $response = $this->buildClient()->post($this->baseUrl . '/oauth2/default/token', [
            'form_params' => [
                'grant_type' => 'password',
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'scope' => 'openid api:oemr',
                'user_role' => 'users',
                'username' => 'admin',
                'password' => 'pass',
            ],
        ]);
        $body = (string) $response->getBody();

        $this->assertSame(403, $response->getStatusCode(), 'Body: ' . $body);
        $this->assertStringContainsString('password_change_required', $body);
        $this->assertStringNotContainsString('access_token', $body);
    }

    #[Test]
    public function testAuthorizationSignInRefusesAUserWhoMustChangeTheirPassword(): void
    {
        $clientId = DcrClient::registerPublic(
            $this->baseUrl,
            'ForcedPasswordChangeOAuthTest-' . bin2hex(random_bytes(3)),
            'openid patient/Patient.read',
            'authorization_code',
            self::REDIRECT_URI,
        );
        $this->clientsToRemove[] = $clientId;

        $http = $this->buildClient();
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $loginPage = $http->get($this->baseUrl . '/oauth2/default/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'response_type' => 'code',
            'scope' => 'openid patient/Patient.read',
            'state' => 'forced-password-change-state',
            'nonce' => 'forced-password-change-nonce',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]));
        $this->assertSame(200, $loginPage->getStatusCode());
        $loginForm = (new Crawler((string) $loginPage->getBody()))
            ->filterXPath('//form[.//input[@name="csrf_token_form"]]');
        $this->assertGreaterThan(0, $loginForm->count(), 'The authorize page should show the sign-in form');

        $postLogin = $http->post($this->baseUrl . $loginForm->attr('action'), [
            'form_params' => [
                'csrf_token_form' => $loginForm->filterXPath('.//input[@name="csrf_token_form"]')->attr('value'),
                'username' => 'admin',
                'password' => 'pass',
                'email' => '',
                'persist_login' => '0',
                'user_role' => 'api',
            ],
        ]);
        $page = new Crawler((string) $postLogin->getBody());

        $this->assertSame(200, $postLogin->getStatusCode());
        $this->assertCount(0, $page->filterXPath('//*[@name="proceed"]'), 'The consent page must not follow');
        $this->assertGreaterThan(0, $page->filterXPath('//div[contains(@class, "alert-danger")]')->count(), 'The sign-in error should show');
        $this->assertCount(0, $page->filterXPath('//input[@name="mfa_type"]'), 'The refusal must come before any MFA challenge');
    }

    private function setGlobal(string $name, string $value): void
    {
        $row = QueryUtils::querySingleRow('SELECT `gl_value` FROM `globals` WHERE `gl_name` = ?', [$name]);
        if (is_array($row)) {
            $original = $row['gl_value'] ?? null;
            $this->originalGlobals[$name] = is_string($original) ? $original : '';
            QueryUtils::sqlStatementThrowException(
                'UPDATE `globals` SET `gl_value` = ? WHERE `gl_name` = ?',
                [$value, $name]
            );
            return;
        }
        $this->originalGlobals[$name] = null;
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `globals` (`gl_name`, `gl_index`, `gl_value`) VALUES (?, 0, ?)',
            [$name, $value]
        );
    }

    private function buildClient(): Client
    {
        return new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => ['max' => 10, 'strict' => true, 'referer' => true, 'protocols' => ['http', 'https']],
            'timeout' => 15,
        ]);
    }
}
