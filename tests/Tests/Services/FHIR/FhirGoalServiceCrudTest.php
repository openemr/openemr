<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Services\FHIR;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRCarePlan;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIREncounter;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRGoal;
use OpenEMR\FHIR\R4\FHIRElement\FHIRId;
use OpenEMR\Services\FHIR\FhirCarePlanService;
use OpenEMR\Services\FHIR\FhirEncounterService;
use OpenEMR\Services\FHIR\FhirGoalService;
use OpenEMR\Tests\Fixtures\FixtureManager;
use OpenEMR\Validators\ProcessingResult;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FHIR Goal Service CRUD Tests
 *
 * Goals are stored in form_care_plan with care_plan_type='goal'. FHIR Goal has no
 * encounter field, so writes require an `encounter-associatedEncounter` FHIR extension
 * pointing at an existing encounter.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @author    Chris Dickman <chrisd@opencoreemr.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class FhirGoalServiceCrudTest extends TestCase
{
    private FixtureManager $fixtureManager;
    private FHIRGoal $fhirGoalFixture;
    private FhirGoalService $fhirGoalService;
    private string $patientUuid;
    private string $encounterUuid;

    protected function setUp(): void
    {
        $this->fixtureManager = new FixtureManager();

        $this->fixtureManager->installPatientFixtures();
        $patientFixture = $this->fixtureManager->getPatientFixtures()[0];
        $this->assertIsArray($patientFixture);
        $patientRecord = QueryUtils::querySingleRow(
            "SELECT uuid FROM patient_data WHERE pubpid = ?",
            [$patientFixture['pubpid']]
        );
        $this->assertIsArray($patientRecord);
        $this->patientUuid = UuidRegistry::uuidToString($patientRecord['uuid']);

        // Create an encounter; Goal writes anchor on it via the encounter extension
        $raw = file_get_contents(__DIR__ . '/../../Fixtures/FHIR/encounter.json');
        $this->assertIsString($raw);
        $encounterRaw = json_decode($raw, true);
        $this->assertIsArray($encounterRaw);
        $encounterPayload = $encounterRaw[0];
        $this->assertIsArray($encounterPayload);
        $encounterPayload['subject'] = ['reference' => 'Patient/' . $this->patientUuid];
        $encounterResource = new FHIREncounter($encounterPayload);

        $encounterService = new FhirEncounterService();
        $encounterService->setLogger($this->createMock(LoggerInterface::class));
        $encounterInsert = $encounterService->insert($encounterResource);
        $this->assertTrue(
            $encounterInsert->isValid(),
            'Encounter insert (setup) failed: ' . json_encode($encounterInsert->getValidationMessages())
        );
        $encounterUuid = $this->firstDataRow($encounterInsert)['euuid'];
        $this->assertIsString($encounterUuid);
        $this->encounterUuid = $encounterUuid;

        $fixture = (array) $this->fixtureManager->getSingleFhirGoalFixture();
        $fixture['subject'] = ['reference' => 'Patient/' . $this->patientUuid];
        $fixture['extension'] = [[
            'url' => 'http://hl7.org/fhir/StructureDefinition/encounter-associatedEncounter',
            'valueReference' => ['reference' => 'Encounter/' . $this->encounterUuid],
        ]];
        $this->fhirGoalFixture = new FHIRGoal($fixture);

        $this->fhirGoalService = new FhirGoalService();
        $this->fhirGoalService->setLogger($this->createMock(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->fixtureManager->removeGoalFixtures();
        // This run's encounter only. The old sweep matched reason LIKE 'test-fixture%', which
        // also deletes the encounters of any other worker running this suite concurrently and
        // fails them with rows that disappeared mid-test. setUp() already captured the uuid.
        if (isset($this->encounterUuid)) {
            QueryUtils::sqlStatementThrowException(
                "DELETE FROM form_encounter WHERE uuid = ?",
                [UuidRegistry::uuidToBytes($this->encounterUuid)]
            );
        }
        $this->fixtureManager->removePatientFixtures();
    }

    #[Test]
    public function testInsertRejectsASoftDeletedEncounter(): void
    {
        // Deleting an encounter flags its newpatient forms row and leaves form_encounter in
        // place; the write must treat it as gone rather than attach data to it.
        QueryUtils::sqlStatementThrowException(
            "UPDATE forms SET deleted = 1 WHERE formdir = 'newpatient' AND encounter = "
            . "(SELECT encounter FROM form_encounter WHERE uuid = ?)",
            [UuidRegistry::uuidToBytes($this->encounterUuid)]
        );

        $this->fhirGoalFixture->setId(new FHIRId());
        $result = $this->fhirGoalService->insert($this->fhirGoalFixture);
        $this->assertFalse($result->isValid());
        $messages = $result->getValidationMessages();
        $this->assertIsArray($messages);
        $this->assertArrayHasKey('encounter', $messages);
    }

    #[Test]
    public function testInsert(): void
    {
        $this->fhirGoalFixture->setId(new FHIRId());
        $result = $this->fhirGoalService->insert($this->fhirGoalFixture);
        $this->assertTrue(
            $result->isValid(),
            'Insert should succeed: ' . json_encode($result->getValidationMessages())
        );

        $data = $this->firstDataRow($result);
        $this->assertArrayHasKey('uuid', $data);
        $uuid = $data['uuid'];
        $this->assertIsString($uuid);
        $this->assertStringContainsString('-SK-', $uuid);
    }

    #[Test]
    public function testSearchByDescription(): void
    {
        // description maps to the care plan code; the query also joins codes, which has its own code column
        $result = $this->fhirGoalService->getAll(['description' => 'no-such-goal-code']);

        $this->assertTrue($result->isValid());
        $this->assertEmpty($result->getInternalErrors());
        $this->assertEmpty($result->getData());
    }

    #[Test]
    public function testInsertWithoutEncounterExtensionReturnsValidationError(): void
    {
        $this->fhirGoalFixture->setId(new FHIRId());
        $payload = $this->fhirGoalFixture->jsonSerialize();
        $payload['extension'] = [];
        $fixture = new FHIRGoal($payload);

        $result = $this->fhirGoalService->insert($fixture);
        $this->assertFalse($result->isValid());
        $this->assertSame([], $result->getData());
    }

    #[Test]
    public function testInsertWithUnknownDescriptionCodeSystemIsRejected(): void
    {
        // As in Medication and CarePlan: a description coding whose system OpenEMR cannot map
        // would read back under a system the caller never sent, so the write is refused.
        // description.text stays, which alone satisfies Goal.description (1..1) -- the refusal
        // has to come from the coding, not from a missing description.
        $payload = $this->fhirGoalFixture->jsonSerialize();
        $description = $payload['description'] ?? [];
        $this->assertIsArray($description);
        $coding = $description['coding'] ?? [];
        $this->assertIsArray($coding);
        $this->assertArrayHasKey(0, $coding);
        $this->assertIsArray($coding[0]);
        $coding[0]['system'] = 'http://example.org/not-a-code-system-openemr-knows';
        $description['coding'] = $coding;
        $payload['description'] = $description;
        $fixture = new FHIRGoal($payload);

        $result = $this->fhirGoalService->insert($fixture);
        $this->assertFalse(
            $result->isValid(),
            'A description coding with an unmappable system should be refused, not stored bare'
        );
        $this->assertSame([], $result->getData());
        $messages = $result->getValidationMessages();
        $this->assertIsArray($messages);
        $this->assertArrayHasKey('description', $messages);
    }

    #[Test]
    public function testInsertWithUnresolvableSubject(): void
    {
        // getUnregisteredUuid(), not UuidRegistry::createUuid(): createUuid() inserts a
        // uuid_registry row, and this test never creates the patient_data row that would carry
        // it, so teardown -- which finds rows through their targets -- cannot see it and
        // the registry row survives every run. An unregistered uuid is just as
        // unresolvable, which is all the test needs.
        $bogusUuid = $this->fixtureManager->getUnregisteredUuid();
        $this->fhirGoalFixture->setId(new FHIRId());
        $payload = $this->fhirGoalFixture->jsonSerialize();
        $payload['subject'] = ['reference' => 'Patient/' . $bogusUuid];
        $fixture = new FHIRGoal($payload);

        $result = $this->fhirGoalService->insert($fixture);
        $this->assertFalse($result->isValid());
        $this->assertSame([], $result->getData());
    }

    #[Test]
    public function testUpdate(): void
    {
        $this->fhirGoalFixture->setId(new FHIRId());
        $insertResult = $this->fhirGoalService->insert($this->fhirGoalFixture);
        $this->assertTrue(
            $insertResult->isValid(),
            'Insert should succeed: ' . json_encode($insertResult->getValidationMessages())
        );
        $fhirId = $this->firstDataRow($insertResult)['uuid'];
        $this->assertIsString($fhirId);

        $payload = $this->fhirGoalFixture->jsonSerialize();
        $payload['id'] = $fhirId;
        $description = $payload['description'] ?? [];
        $this->assertIsArray($description);
        $description['text'] = 'test-fixture updated goal description';
        $payload['description'] = $description;
        $updated = new FHIRGoal($payload);

        $result = $this->fhirGoalService->update($fhirId, $updated);
        $this->assertTrue(
            $result->isValid(),
            'Update should succeed: ' . json_encode($result->getValidationMessages())
        );
        $this->assertNotEmpty($result->getData());
    }

    #[Test]
    public function testUpdateWithBadSurrogateKey(): void
    {
        $result = $this->fhirGoalService->update('bad-uuid', $this->fhirGoalFixture);
        $this->assertFalse($result->isValid());
        $this->assertSame([], $result->getData());
    }

    #[Test]
    public function testInsertWithoutLifecycleStatusReturnsValidationError(): void
    {
        $this->fhirGoalFixture->setId(new FHIRId());
        $payload = $this->fhirGoalFixture->jsonSerialize();
        unset($payload['lifecycleStatus']);
        $fixture = new FHIRGoal($payload);

        $result = $this->fhirGoalService->insert($fixture);
        $this->assertFalse($result->isValid());
        $this->assertSame([], $result->getData());
    }

    /**
     * CarePlan and Goal live in the same `form_care_plan` table, separated only by
     * `care_plan_type`, and share the {encounter-uuid}-SK-{form-id} surrogate key. A CarePlan PUT
     * aimed at a Goal's id must not resolve: CarePlan writes are gated on patients/med while Goal
     * writes require admin/super, and CarePlanService::replace() deletes before it inserts.
     */
    #[Test]
    public function testCarePlanUpdateCannotReplaceGoalRows(): void
    {
        $this->fhirGoalFixture->setId(new FHIRId());
        $insert = $this->fhirGoalService->insert($this->fhirGoalFixture);
        $this->assertTrue(
            $insert->isValid(),
            'Goal insert (setup) failed: ' . json_encode($insert->getValidationMessages())
        );

        $goalUuid = $this->firstDataRow($insert)['uuid'];
        $this->assertIsString($goalUuid);
        $parts = explode('-SK-', $goalUuid);
        $this->assertCount(2, $parts);
        $formId = (int) $parts[1];
        $this->assertGreaterThan(0, $formId);

        $goalRowsBefore = QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS goalRows FROM form_care_plan WHERE id = ? AND care_plan_type = 'goal'",
            'goalRows',
            [$formId]
        );
        $this->assertIsNumeric($goalRowsBefore);
        $this->assertGreaterThan(0, (int) $goalRowsBefore);

        $carePlanPayload = (array) $this->fixtureManager->getSingleFhirCarePlanFixture();
        $carePlanPayload['subject'] = ['reference' => 'Patient/' . $this->patientUuid];
        $carePlanPayload['encounter'] = ['reference' => 'Encounter/' . $this->encounterUuid];

        $carePlanService = new FhirCarePlanService();
        $carePlanService->setLogger($this->createMock(LoggerInterface::class));
        $result = $carePlanService->update($goalUuid, new FHIRCarePlan($carePlanPayload));

        $this->assertFalse($result->isValid(), 'A CarePlan PUT against a Goal id must be rejected');

        $goalRowsAfter = QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS goalRows FROM form_care_plan WHERE id = ? AND care_plan_type = 'goal'",
            'goalRows',
            [$formId]
        );
        $this->assertIsNumeric($goalRowsAfter);
        $this->assertSame(
            (int) $goalRowsBefore,
            (int) $goalRowsAfter,
            'Goal rows must survive a CarePlan PUT aimed at their surrogate key'
        );
    }

    /**
     * Reads the first row of a ProcessingResult, asserting the shape as it goes so a
     * failed insert surfaces as a test failure rather than a type error downstream.
     *
     * @return array<mixed>
     */
    private function firstDataRow(ProcessingResult $result): array
    {
        $data = $result->getData();
        $this->assertIsArray($data);
        $this->assertArrayHasKey(0, $data);
        $row = $data[0];
        $this->assertIsArray($row);

        return $row;
    }
}
