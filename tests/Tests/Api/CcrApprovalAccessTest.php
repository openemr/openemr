<?php

/**
 * Regression tests for GHSA-86hf-j825-r56h: approving a CCR import writes
 * patient demographics, so the CCR module takes send_to_hie or admin/super,
 * and the approval takes the session's CSRF token.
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
use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Auth\AuthHash;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Gacl\GaclApi;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

use function Symfony\Component\String\u;

final class CcrApprovalAccessTest extends TestCase
{
    private const MODULE = '/interface/modules/zend_modules/public/ccr';
    private const APPROVE = '/interface/modules/zend_modules/public/ccr/revandapprove';
    private const USERNAME = 'fixture-ccr-user';
    private const PASSWORD = 'fixture-Ccr-user-1';
    private const GROUP_VALUE = 'fixture-ccr-user';
    private const GROUP_NAME = 'Fixture CCR User';
    private const PATIENT = 991638001;

    private string $baseUrl = '';
    private Client $http;
    private GaclApi $gacl;
    private bool $aclCreated = false;
    private ?int $userId = null;
    private ?string $userUuid = null;

    protected function setUp(): void
    {
        // Set first: tearDown() runs after a skip and reads it.
        $this->gacl = new GaclApi();
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        $this->http = new Client(['verify' => false, 'http_errors' => false, 'cookies' => new CookieJar(), 'allow_redirects' => true, 'timeout' => 30]);
        if ($this->http->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            // @codeCoverageIgnoreStart
            // Defensive — CI runs this suite behind Apache or nginx, and the built-in
            // webserver lane skips above, so no CI run reaches this branch.
            $message = 'The CCR approval test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM `patient_data` WHERE `pid` = ?', [self::PATIENT]);
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `patient_data` (`pid`, `fname`, `lname`) VALUES (?, ?, ?)',
            [self::PATIENT, 'Original', 'Patient'],
        );
    }

    protected function tearDown(): void
    {
        $this->removeUser();
        QueryUtils::sqlStatementThrowException('DELETE FROM `patient_data` WHERE `pid` = ?', [self::PATIENT]);
    }

    #[Test]
    public function aUserWithoutCcrAccessCannotOpenTheModule(): void
    {
        $this->signInAsFixtureUser();

        self::assertSame(Response::HTTP_FORBIDDEN, $this->http->get($this->baseUrl . self::MODULE)->getStatusCode());
    }

    #[Test]
    public function aUserWithoutCcrAccessCannotApprove(): void
    {
        $token = $this->signInAsFixtureUser();

        $response = $this->approve($token);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('Original', $this->firstName());
    }

    #[Test]
    public function anApprovalWithoutTheSessionTokenChangesNothing(): void
    {
        $this->signIn('admin', 'pass');

        $response = $this->approve(null);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertStringContainsString('Authentication Error', (string) $response->getBody());
        self::assertSame('Original', $this->firstName());
    }

    #[Test]
    public function anApprovalWithAWrongTokenChangesNothing(): void
    {
        $this->signIn('admin', 'pass');

        $response = $this->approve('wrong');

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertStringContainsString('Authentication Error', (string) $response->getBody());
        self::assertSame('Original', $this->firstName());
    }

    /**
     * Signs in as a user whose only group grants patients/demo, and returns
     * the session's CSRF token.
     */
    private function signInAsFixtureUser(): string
    {
        $this->userUuid = (new UuidRegistry(['table_name' => 'users']))->createUuid();
        $this->userId = QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO users (uuid, username, fname, lname, active, authorized)
            VALUES (?, ?, 'Fixture', 'Ccr', 1, 1)
            SQL,
            [$this->userUuid, self::USERNAME],
        );
        $password = self::PASSWORD;
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO users_secure (id, username, password, last_update_password) VALUES (?, ?, ?, NOW())',
            [$this->userId, self::USERNAME, (new AuthHash())->passwordHash($password)],
        );
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO `groups` (name, user) VALUES ('Default', ?)
            SQL,
            [self::USERNAME],
        );

        // The same calls the ACL administration screen makes to add a group and give it ACOs.
        AclExtended::aclAdd(self::GROUP_NAME, self::GROUP_VALUE, 'write', 'fixture CCR group');
        $this->aclCreated = true;
        AclExtended::aclAddAcos(self::GROUP_NAME, 'write', [$this->gacl->get_object_id('patients', 'demo', 'ACO')]);
        $this->gacl->add_object('users', 'Fixture Ccr', self::USERNAME, 10, 0, 'ARO');
        $this->gacl->add_group_object($this->gacl->get_group_id(self::GROUP_VALUE, self::GROUP_NAME, 'ARO'), 'users', self::USERNAME, 'ARO');

        return $this->signIn(self::USERNAME, self::PASSWORD);
    }

    /**
     * Signs in and returns the session's CSRF token.
     */
    private function signIn(string $username, string $password): string
    {
        $this->http->get($this->baseUrl . '/interface/login/login.php?site=default');
        // A successful login lands on the main page, which carries the session's CSRF token.
        $login = $this->http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => ['authUser' => $username, 'clearPass' => $password, 'languageChoice' => '1', 'new_login_session_management' => '1'],
        ]);
        $match = u((string) $login->getBody())->match('/var csrf_token_js = "([0-9a-f]+)"/');
        $token = $match[1] ?? null;
        self::assertIsString($token, 'the signed-in main page carries a CSRF token');
        return $token;
    }

    /**
     * Posts an approval that would set the fixture patient's first name.
     */
    private function approve(?string $token): ResponseInterface
    {
        $form = [
            'setval' => 'approve',
            'pid' => (string) self::PATIENT,
            'document_id' => '0',
            'amid' => '0',
            'patient_data-fname-sel' => 'update',
            'patient_data-fname' => 'Imported',
        ];
        if ($token !== null) {
            $form['csrf_token_form'] = $token;
        }
        return $this->http->post($this->baseUrl . self::APPROVE, ['allow_redirects' => false, 'form_params' => $form]);
    }

    private function firstName(): string
    {
        $fname = QueryUtils::fetchSingleValue('SELECT `fname` FROM `patient_data` WHERE `pid` = ?', 'fname', [self::PATIENT]);
        self::assertIsString($fname);
        return $fname;
    }

    private function removeUser(): void
    {
        $aroId = $this->gacl->get_object_id('users', self::USERNAME, 'ARO');
        if ($aroId > 0) {
            $this->gacl->del_object($aroId, 'ARO', true);
        }
        if ($this->aclCreated) {
            AclExtended::aclRemove(self::GROUP_NAME, 'write');
        }
        if ($this->userId !== null) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `groups` WHERE user = ?', [self::USERNAME]);
            QueryUtils::sqlStatementThrowException('DELETE FROM users_secure WHERE id = ?', [$this->userId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id = ?', [$this->userId]);
        }
        if ($this->userUuid !== null) {
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                DELETE FROM uuid_registry
                WHERE table_name = 'users' AND uuid = ?
                SQL,
                [$this->userUuid],
            );
        }
    }
}
