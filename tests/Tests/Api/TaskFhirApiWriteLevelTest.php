<?php

/**
 * FHIR Task API tests: creating and updating a Task takes the write level of patients/med,
 * the same as the other FHIR write routes, while reading one takes any level.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Api;

use OpenEMR\Common\Acl\AclExtended;
use OpenEMR\Common\Auth\AuthHash;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Gacl\GaclApi;
use OpenEMR\Tests\Fixtures\ConditionFixtureManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class TaskFhirApiWriteLevelTest extends TestCase
{
    private const USERNAME = 'fixture-task-viewer';
    private const PASSWORD = 'fixture-Task-viewer-1';
    private const GROUP_VALUE = 'fixture-task-viewer';
    private const GROUP_NAME = 'Fixture Task Viewer';

    private ApiTestClient $testClient;
    private ConditionFixtureManager $fixtures;
    private GaclApi $gacl;
    private ?string $userUuid = null;
    private ?int $userId = null;
    private bool $aclCreated = false;
    private string $patientUuid;
    private string $taskUuid;

    protected function setUp(): void
    {
        $this->gacl = new GaclApi();
        $this->fixtures = new ConditionFixtureManager();
        $patient = $this->fixtures->createTestPatient();
        $patientUuid = $patient['uuid'] ?? null;
        $pid = $patient['pid'] ?? null;
        if (!is_string($patientUuid) || !is_int($pid)) {
            throw new \RuntimeException('the fixture patient has no uuid or pid');
        }
        $this->patientUuid = $patientUuid;
        $this->taskUuid = $this->insertTask($pid);
        $this->createViewOnlyUser();

        $baseUrl = getenv("OPENEMR_BASE_URL_API", true) ?: "https://localhost";
        $this->testClient = new ApiTestClient($baseUrl, false);
        $this->testClient->setAuthTokenOrFail(
            ApiTestClient::OPENEMR_AUTH_ENDPOINT,
            ['username' => self::USERNAME, 'password' => self::PASSWORD]
        );
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->testClient)) {
                $this->testClient->cleanupRevokeAuth();
            }
        } finally {
            if (isset($this->testClient)) {
                $this->testClient->cleanupClient();
            }
            $this->removeViewOnlyUser();
            if (isset($this->patientUuid)) {
                // Also removes any task a failing run let through.
                $patientTasks = 'SELECT t.uuid FROM task t JOIN patient_data p ON p.pid = t.patient_id WHERE p.uuid = ?';
                $patient = [UuidRegistry::uuidToBytes($this->patientUuid)];
                QueryUtils::sqlStatementThrowException("DELETE FROM uuid_registry WHERE table_name = 'task' AND uuid IN (SELECT uuid FROM ($patientTasks) AS patient_tasks)", $patient);
                QueryUtils::sqlStatementThrowException("DELETE FROM task WHERE uuid IN (SELECT uuid FROM ($patientTasks) AS patient_tasks)", $patient);
            }
            $this->fixtures->removeFixtures();
        }
    }

    /**
     * A user whose only group grants patients/med and patients/demo at the view level.
     */
    private function createViewOnlyUser(): void
    {
        $this->userUuid = (new UuidRegistry(['table_name' => 'users']))->createUuid();
        $this->userId = QueryUtils::sqlInsert(
            "INSERT INTO users (uuid, username, fname, lname, active, authorized) VALUES (?, ?, 'Fixture', 'Viewer', 1, 1)",
            [$this->userUuid, self::USERNAME]
        );
        $password = self::PASSWORD;
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO users_secure (id, username, password, last_update_password) VALUES (?, ?, ?, NOW())',
            [$this->userId, self::USERNAME, (new AuthHash())->passwordHash($password)]
        );
        QueryUtils::sqlStatementThrowException("INSERT INTO `groups` (name, user) VALUES ('Default', ?)", [self::USERNAME]);

        // The same calls the ACL administration screen makes to add a group and give it ACOs.
        AclExtended::aclAdd(self::GROUP_NAME, self::GROUP_VALUE, 'view', 'fixture view-only group');
        $this->aclCreated = true;
        AclExtended::aclAddAcos(self::GROUP_NAME, 'view', [
            $this->gacl->get_object_id('patients', 'med', 'ACO'),
            $this->gacl->get_object_id('patients', 'demo', 'ACO'),
        ]);
        $this->gacl->add_object('users', 'Fixture Viewer', self::USERNAME, 10, 0, 'ARO');
        $this->gacl->add_group_object($this->gacl->get_group_id(self::GROUP_VALUE, self::GROUP_NAME, 'ARO'), 'users', self::USERNAME, 'ARO');
    }

    private function removeViewOnlyUser(): void
    {
        $aroId = $this->gacl->get_object_id('users', self::USERNAME, 'ARO');
        if ($aroId > 0) {
            $this->gacl->del_object($aroId, 'ARO', true);
        }
        if ($this->aclCreated) {
            AclExtended::aclRemove(self::GROUP_NAME, 'view');
        }
        if ($this->userId !== null) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `groups` WHERE user = ?', [self::USERNAME]);
            QueryUtils::sqlStatementThrowException('DELETE FROM users_secure WHERE id = ?', [$this->userId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM users WHERE id = ?', [$this->userId]);
        }
        if ($this->userUuid !== null) {
            QueryUtils::sqlStatementThrowException("DELETE FROM uuid_registry WHERE table_name = 'users' AND uuid = ?", [$this->userUuid]);
        }
    }

    private function insertTask(int $pid): string
    {
        $uuid = UuidRegistry::getRegistryForTable('task')->createUuid();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO task (uuid, patient_id, status, intent, code, code_system, description, authored_on) VALUES (?, ?, 'requested', 'order', 'fulfill', 'http://hl7.org/fhir/CodeSystem/task-code', 'Call the patient about results', '2026-11-01 09:00:00')",
            [$uuid, (string)$pid]
        );
        return UuidRegistry::uuidToString($uuid);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(string $description): array
    {
        return [
            'resourceType' => 'Task',
            'status' => 'cancelled',
            'intent' => 'order',
            'code' => ['coding' => [['system' => 'http://hl7.org/fhir/CodeSystem/task-code', 'code' => 'fulfill']]],
            'description' => $description,
            'for' => ['reference' => 'Patient/' . $this->patientUuid],
        ];
    }

    /**
     * @return array{status: string, description: string, count: int}
     */
    private function storedTasks(): array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT t.status, t.description, (SELECT COUNT(*) FROM task c WHERE c.patient_id = t.patient_id) AS count FROM task t WHERE t.uuid = ?',
            [UuidRegistry::uuidToBytes($this->taskUuid)]
        );
        if (!is_array($row) || !is_string($row['status'] ?? null) || !is_string($row['description'] ?? null) || !is_numeric($row['count'] ?? null)) {
            throw new \RuntimeException('the fixture task is missing');
        }
        return ['status' => $row['status'], 'description' => $row['description'], 'count' => (int)$row['count']];
    }

    public function testAViewLevelUserCanReadATask(): void
    {
        $result = $this->testClient->getOne('/apis/default/fhir/Task', $this->taskUuid);
        $this->assertSame(Response::HTTP_OK, $result->getStatusCode(), (string)$result->getBody());
    }

    public function testAViewLevelUserCannotCreateATask(): void
    {
        $result = $this->testClient->post('/apis/default/fhir/Task', $this->body('Created at the view level'));
        $this->assertSame(Response::HTTP_FORBIDDEN, $result->getStatusCode(), (string)$result->getBody());
        $this->assertSame(1, $this->storedTasks()['count']);
    }

    public function testAViewLevelUserCannotUpdateATask(): void
    {
        $result = $this->testClient->put('/apis/default/fhir/Task', $this->taskUuid, $this->body('Updated at the view level') + ['id' => $this->taskUuid]);
        $this->assertSame(Response::HTTP_FORBIDDEN, $result->getStatusCode(), (string)$result->getBody());
        $this->assertSame(['status' => 'requested', 'description' => 'Call the patient about results', 'count' => 1], $this->storedTasks());
    }
}
