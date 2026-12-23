<?php

/**
 * Regression tests for GHSA-r65f-fxf6-4fwr: the fee sheet's diagnosis page
 * deletes and clears billing rows, so it takes encounters/coding to open and
 * the write level of it to change a row.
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
use Symfony\Component\HttpFoundation\Response;

use function Symfony\Component\String\u;

final class DiagnosisFullAccessTest extends TestCase
{
    private const PAGE = '/interface/patient_file/encounter/diagnosis_full.php';
    private const USERNAME = 'fixture-diagnosis-user';
    private const PASSWORD = 'fixture-Diagnosis-user-1';
    private const GROUP_VALUE = 'fixture-diagnosis-user';
    private const GROUP_NAME = 'Fixture Diagnosis User';
    private const PATIENT = 991639001;
    private const ENCOUNTER = 991639101;

    private string $baseUrl = '';
    private Client $http;
    private GaclApi $gacl;
    private ?string $aclLevel = null;
    private ?int $userId = null;
    private ?string $userUuid = null;
    private int $billingId = 0;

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
            $message = 'The diagnosis page test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }
        // encounter_top.php opens only an encounter the patient has (EncounterSensitivityGuard).
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO `patient_data` (`pid`, `fname`, `lname`)
            VALUES (?, 'Fixture', 'Diagnosis')
            SQL,
            [self::PATIENT],
        );
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO `form_encounter` (`date`, `pid`, `encounter`)
            VALUES (NOW(), ?, ?)
            SQL,
            [self::PATIENT, self::ENCOUNTER],
        );
        $this->billingId = QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO `billing` (
                `date`, `code_type`, `code`, `pid`, `encounter`, `activity`, `justify`
            )
            VALUES (NOW(), 'CPT4', '99213', ?, ?, 1, 'ICD10:J06.9')
            SQL,
            [self::PATIENT, self::ENCOUNTER],
        );
    }

    protected function tearDown(): void
    {
        $this->removeUser();
        QueryUtils::sqlStatementThrowException('DELETE FROM `billing` WHERE `pid` = ?', [self::PATIENT]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `form_encounter` WHERE `pid` = ?', [self::PATIENT]);
        QueryUtils::sqlStatementThrowException('DELETE FROM `patient_data` WHERE `pid` = ?', [self::PATIENT]);
    }

    #[Test]
    public function aUserWithoutCodingAccessCannotOpenThePage(): void
    {
        $this->signInWith('view', 'patients', 'demo');

        self::assertSame(Response::HTTP_FORBIDDEN, $this->http->get($this->baseUrl . self::PAGE)->getStatusCode());
    }

    #[Test]
    public function aUserWithoutCodingAccessCannotDeleteOrClearABillingRow(): void
    {
        $token = $this->signInWith('view', 'patients', 'demo');

        self::assertSame(Response::HTTP_FORBIDDEN, $this->change('delete', $token));
        self::assertSame(Response::HTTP_FORBIDDEN, $this->change('clear', $token));
        self::assertSame(['activity' => 1, 'justify' => 'ICD10:J06.9'], $this->billingRow());
    }

    #[Test]
    public function aUserWhoCanOnlyViewCodingCannotDeleteOrClearABillingRow(): void
    {
        $token = $this->signInWith('view', 'encounters', 'coding');

        self::assertSame(Response::HTTP_OK, $this->http->get($this->baseUrl . self::PAGE)->getStatusCode());
        self::assertSame(Response::HTTP_FORBIDDEN, $this->change('delete', $token));
        self::assertSame(Response::HTTP_FORBIDDEN, $this->change('clear', $token));
        self::assertSame(['activity' => 1, 'justify' => 'ICD10:J06.9'], $this->billingRow());
    }

    #[Test]
    public function aUserWhoCanWriteAllCodingCanDeleteABillingRow(): void
    {
        $token = $this->signInWith('write', 'encounters', 'coding_a');
        // Open the row's encounter first, as the fee sheet does.
        $opened = $this->http->get($this->baseUrl . '/interface/patient_file/encounter/encounter_top.php?' . http_build_query(['set_pid' => self::PATIENT, 'set_encounter' => self::ENCOUNTER, 'csrf_token_form' => $token]));
        self::assertSame(Response::HTTP_OK, $opened->getStatusCode(), 'the encounter opens');

        self::assertSame(Response::HTTP_OK, $this->change('delete', $token));
        self::assertSame(0, $this->billingRow()['activity']);
    }

    /**
     * Signs in as a user whose only group grants one ACO at one level, and
     * returns the session's CSRF token.
     */
    private function signInWith(string $level, string $section, string $value): string
    {
        $this->userUuid = (new UuidRegistry(['table_name' => 'users']))->createUuid();
        $this->userId = QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO users (uuid, username, fname, lname, active, authorized)
            VALUES (?, ?, 'Fixture', 'Diagnosis', 1, 1)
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
        AclExtended::aclAdd(self::GROUP_NAME, self::GROUP_VALUE, $level, 'fixture diagnosis page group');
        $this->aclLevel = $level;
        AclExtended::aclAddAcos(self::GROUP_NAME, $level, [$this->gacl->get_object_id($section, $value, 'ACO')]);
        $this->gacl->add_object('users', 'Fixture Diagnosis', self::USERNAME, 10, 0, 'ARO');
        $this->gacl->add_group_object($this->gacl->get_group_id(self::GROUP_VALUE, self::GROUP_NAME, 'ARO'), 'users', self::USERNAME, 'ARO');

        $this->http->get($this->baseUrl . '/interface/login/login.php?site=default');
        // A successful login lands on the main page, which carries the session's CSRF token.
        $login = $this->http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => ['authUser' => self::USERNAME, 'clearPass' => self::PASSWORD, 'languageChoice' => '1', 'new_login_session_management' => '1'],
        ]);
        $match = u((string) $login->getBody())->match('/var csrf_token_js = "([0-9a-f]+)"/');
        $token = $match[1] ?? null;
        self::assertIsString($token, 'the signed-in main page carries a CSRF token');
        return $token;
    }

    private function change(string $mode, string $token): int
    {
        $query = http_build_query(['mode' => $mode, 'id' => $this->billingId, 'csrf_token_form' => $token]);
        return $this->http->get($this->baseUrl . self::PAGE . '?' . $query)->getStatusCode();
    }

    /**
     * @return array{activity: int, justify: string}
     */
    private function billingRow(): array
    {
        $row = QueryUtils::querySingleRow('SELECT `activity`, `justify` FROM `billing` WHERE `id` = ?', [$this->billingId]);
        $activity = is_array($row) ? $row['activity'] ?? null : null;
        $justify = is_array($row) ? $row['justify'] ?? null : null;
        if (is_string($activity) && ctype_digit($activity)) {
            $activity = (int) $activity;
        }
        if (!is_int($activity) || !is_string($justify)) {
            // @codeCoverageIgnoreStart
            // Defensive — setUp() inserts the row every test reads, so CI never reaches this.
            self::fail('the fixture billing row is missing');
            // @codeCoverageIgnoreEnd
        }
        return ['activity' => $activity, 'justify' => $justify];
    }

    private function removeUser(): void
    {
        $aroId = $this->gacl->get_object_id('users', self::USERNAME, 'ARO');
        if ($aroId > 0) {
            $this->gacl->del_object($aroId, 'ARO', true);
        }
        if ($this->aclLevel !== null) {
            AclExtended::aclRemove(self::GROUP_NAME, $this->aclLevel);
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
