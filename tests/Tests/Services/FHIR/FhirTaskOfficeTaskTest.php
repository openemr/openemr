<?php

/**
 * Office tasks (no patient) are left out of the FHIR Task API. The task list shows them only to
 * users with patients/notes, but the API checks patients/med, and Task.for is required there.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\FHIR;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRTask;
use OpenEMR\Services\FHIR\FhirTaskService;
use OpenEMR\Services\TaskService;
use OpenEMR\Tests\Fixtures\FixtureManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FhirTaskOfficeTaskTest extends TestCase
{
    private FixtureManager $fixtures;

    private int $pid;

    private string $patientUuid;

    /** @var list<string> */
    private array $tasks = [];

    /** Installs a patient for the patient's task. */
    protected function setUp(): void
    {
        $this->fixtures = new FixtureManager();
        $this->fixtures->installPatientFixtures();
        $fixture = $this->fixtures->getPatientFixtures()[0];
        self::assertIsArray($fixture);
        $row = QueryUtils::querySingleRow('SELECT pid, uuid FROM patient_data WHERE pubpid = ?', [$fixture['pubpid']]);
        self::assertIsArray($row);
        self::assertIsNumeric($row['pid']);
        self::assertIsString($row['uuid']);
        $this->pid = intval($row['pid']);
        $this->patientUuid = UuidRegistry::uuidToString($row['uuid']);
    }

    /** Removes the tasks and the patient. */
    protected function tearDown(): void
    {
        foreach ($this->tasks as $uuid) {
            $bytes = UuidRegistry::uuidToBytes($uuid);
            QueryUtils::sqlStatementThrowException('DELETE n FROM task_note AS n JOIN task AS t ON t.id = n.task_id WHERE t.uuid = ?', [$bytes]);
            QueryUtils::sqlStatementThrowException('DELETE FROM task WHERE uuid = ?', [$bytes]);
            QueryUtils::sqlStatementThrowException("DELETE FROM uuid_registry WHERE table_name = 'task' AND uuid = ?", [$bytes]);
        }
        $this->fixtures->removePatientFixtures();
    }

    /** An office task isn't found by search or read; the patient's task is. */
    #[Test]
    public function anOfficeTaskIsNotSearchedOrRead(): void
    {
        $office = $this->task(null);
        $patient = $this->task($this->pid);
        $service = new FhirTaskService();

        $data = $service->getAll(['_id' => $office . ',' . $patient])->getData();
        self::assertIsArray($data);
        $found = array_map(static fn(mixed $task): string => $task instanceof FHIRTask ? (string)$task->getId() : '', $data);
        self::assertSame([$patient], $found);
        self::assertSame([], $service->getOne($office)->getData());
    }

    /** An office task can't be updated through the API: it isn't there to update. */
    #[Test]
    public function anOfficeTaskIsNotUpdated(): void
    {
        $office = $this->task(null);
        $result = (new FhirTaskService())->update($office, new FHIRTask([
            'resourceType' => 'Task',
            'status' => 'completed',
            'intent' => 'order',
            'for' => ['reference' => 'Patient/' . $this->patientUuid],
        ]));

        self::assertSame([], $result->getData());
        $status = QueryUtils::fetchSingleValue('SELECT status FROM task WHERE uuid = ?', 'status', [UuidRegistry::uuidToBytes($office)]);
        self::assertSame('requested', $status);
    }

    /** A task for the patient, or an office task for none; its uuid. */
    private function task(?int $pid): string
    {
        $uuid = (new TaskService())->insert(['status' => 'requested', 'intent' => 'order', 'description' => 'Call the landlord'], $pid, null);
        $this->tasks[] = $uuid;
        return $uuid;
    }
}
