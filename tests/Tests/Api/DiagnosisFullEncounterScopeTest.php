<?php

/**
 * The fee sheet's diagnosis page deletes and clears billing rows by an id from
 * the request. A write reaches only a row in the session's patient and
 * encounter, and a user with encounters/coding but not coding_a may change
 * only encounters they created.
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

final class DiagnosisFullEncounterScopeTest extends TestCase
{
    private const PAGE = '/interface/patient_file/encounter/diagnosis_full.php';
    private const USERNAME = 'fixture-scope-user';
    private const PASSWORD = 'fixture-Scope-user-1';
    private const GROUP_VALUE = 'fixture-scope-user';
    private const GROUP_NAME = 'Fixture Scope User';
    private const PATIENT = 991771001;
    private const OTHER_PATIENT = 991771002;
    private const ENCOUNTER = 991771101;
    private const OTHER_ENCOUNTER = 991771102;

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
            $message = 'The diagnosis page scope test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }
        $this->cleanFixtureRows();
    }

    protected function tearDown(): void
    {
        $this->removeUser();
        $this->cleanFixtureRows();
    }

    #[Test]
    public function aWriteWithNoOpenEncounterIsRejected(): void
    {
        $row = $this->insertBilling(self::PATIENT, self::ENCOUNTER);
        $token = $this->signInWith('coding_a');

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->change('delete', $row, $token));
        self::assertSame(1, $this->activity($row));
    }

    #[Test]
    public function aWriteCannotReachARowInAnotherEncounterOrPatient(): void
    {
        $otherEncounterRow = $this->insertBilling(self::PATIENT, self::OTHER_ENCOUNTER);
        $otherPatientRow = $this->insertBilling(self::OTHER_PATIENT, self::ENCOUNTER);
        $token = $this->signInWith('coding_a');
        $this->openEncounter($token);

        $this->change('delete', $otherEncounterRow, $token);
        $this->change('delete', $otherPatientRow, $token);

        self::assertSame(1, $this->activity($otherEncounterRow));
        self::assertSame(1, $this->activity($otherPatientRow));
    }

    #[Test]
    public function aCodingUserCannotChangeAnEncounterSomeoneElseCreated(): void
    {
        $row = $this->insertBilling(self::PATIENT, self::ENCOUNTER);
        $this->insertNewpatientForm('someone-else');
        $token = $this->signInWith('coding');
        $this->openEncounter($token);

        self::assertSame(Response::HTTP_FORBIDDEN, $this->change('delete', $row, $token));
        self::assertSame(1, $this->activity($row));
    }

    #[Test]
    public function aCodingUserCanChangeAnEncounterTheyCreated(): void
    {
        $row = $this->insertBilling(self::PATIENT, self::ENCOUNTER);
        $this->insertNewpatientForm(self::USERNAME);
        $token = $this->signInWith('coding');
        $this->openEncounter($token);

        self::assertSame(Response::HTTP_OK, $this->change('delete', $row, $token));
        self::assertSame(0, $this->activity($row));
    }

    #[Test]
    public function aCodingAUserCanChangeAnEncounterSomeoneElseCreated(): void
    {
        $row = $this->insertBilling(self::PATIENT, self::ENCOUNTER);
        $this->insertNewpatientForm('someone-else');
        $token = $this->signInWith('coding_a');
        $this->openEncounter($token);

        self::assertSame(Response::HTTP_OK, $this->change('delete', $row, $token));
        self::assertSame(0, $this->activity($row));
    }

    /**
     * Signs in as a user whose only group grants one encounters ACO at the
     * write level, and returns the session's CSRF token.
     */
    private function signInWith(string $value): string
    {
        $this->userUuid = (new UuidRegistry(['table_name' => 'users']))->createUuid();
        $this->userId = QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO users (uuid, username, fname, lname, active, authorized)
            VALUES (?, ?, 'Fixture', 'Scope', 1, 1)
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
        AclExtended::aclAdd(self::GROUP_NAME, self::GROUP_VALUE, 'write', 'fixture diagnosis scope group');
        $this->aclCreated = true;
        AclExtended::aclAddAcos(self::GROUP_NAME, 'write', [$this->gacl->get_object_id('encounters', $value, 'ACO')]);
        $this->gacl->add_object('users', 'Fixture Scope', self::USERNAME, 10, 0, 'ARO');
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

    /**
     * Opens the fixture patient's encounter, as the fee sheet does.
     */
    private function openEncounter(string $token): void
    {
        // encounter_top.php opens only an encounter the patient has (EncounterSensitivityGuard).
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            INSERT INTO `patient_data` (`pid`, `fname`, `lname`)
            VALUES (?, 'Fixture', 'Scope')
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
        $opened = $this->http->get($this->baseUrl . '/interface/patient_file/encounter/encounter_top.php?' . http_build_query(['set_pid' => self::PATIENT, 'set_encounter' => self::ENCOUNTER, 'csrf_token_form' => $token]));
        self::assertSame(Response::HTTP_OK, $opened->getStatusCode(), 'the encounter opens');
    }

    private function change(string $mode, int $row, string $token): int
    {
        $query = http_build_query(['mode' => $mode, 'id' => $row, 'csrf_token_form' => $token]);
        return $this->http->get($this->baseUrl . self::PAGE . '?' . $query)->getStatusCode();
    }

    private function insertBilling(int $pid, int $encounter): int
    {
        return QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO `billing` (
                `date`, `code_type`, `code`, `pid`, `encounter`, `activity`, `justify`
            )
            VALUES (NOW(), 'CPT4', '99213', ?, ?, 1, 'ICD10:J06.9')
            SQL,
            [$pid, $encounter],
        );
    }

    private function insertNewpatientForm(string $user): void
    {
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO `forms` (
                `date`,
                `encounter`,
                `form_name`,
                `form_id`,
                `pid`,
                `user`,
                `deleted`,
                `formdir`
            )
            VALUES (NOW(), ?, 'New Patient Encounter', 1, ?, ?, 0, 'newpatient')
            SQL,
            [self::ENCOUNTER, self::PATIENT, $user],
        );
    }

    private function activity(int $row): int
    {
        $activity = QueryUtils::fetchSingleValue('SELECT `activity` FROM `billing` WHERE `id` = ?', 'activity', [$row]);
        if (is_string($activity) && ctype_digit($activity)) {
            $activity = (int) $activity;
        }
        if (!is_int($activity)) {
            // @codeCoverageIgnoreStart
            // Defensive — every test inserts the row it reads, so CI never reaches this.
            self::fail('the fixture billing row is missing');
            // @codeCoverageIgnoreEnd
        }
        return $activity;
    }

    private function cleanFixtureRows(): void
    {
        foreach ([self::PATIENT, self::OTHER_PATIENT] as $pid) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `billing` WHERE `pid` = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `forms` WHERE `pid` = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `form_encounter` WHERE `pid` = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `patient_data` WHERE `pid` = ?', [$pid]);
        }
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
