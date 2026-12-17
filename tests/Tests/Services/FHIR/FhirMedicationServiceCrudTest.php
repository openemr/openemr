<?php

declare(strict_types=1);

namespace OpenEMR\Tests\Services\FHIR;

use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedication;
use OpenEMR\FHIR\R4\FHIRElement\FHIRId;
use OpenEMR\Services\FHIR\FhirMedicationService;
use OpenEMR\Tests\Fixtures\FixtureManager;
use OpenEMR\Validators\ProcessingResult;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * FHIR Medication Service CRUD Tests
 *
 * Medication is master data; not patient-bound. Writes target the `drugs` table only —
 * batch (lot/expiration/manufacturer) lives on drug_inventory and is intentionally
 * not round-trip-writable through this endpoint.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @author    Chris Dickman <chrisd@opencoreemr.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
final class FhirMedicationServiceCrudTest extends TestCase
{
    private FixtureManager $fixtureManager;
    private FHIRMedication $fhirMedicationFixture;
    private FhirMedicationService $fhirMedicationService;

    protected function setUp(): void
    {
        $this->fixtureManager = new FixtureManager();

        $fixture = (array) $this->fixtureManager->getSingleFhirMedicationFixture();
        $this->fhirMedicationFixture = new FHIRMedication($fixture);

        $this->fhirMedicationService = new FhirMedicationService();
        $this->fhirMedicationService->setLogger($this->createMock(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->fixtureManager->removeMedicationFixtures();
    }

    #[Test]
    public function testInsert(): void
    {
        $this->fhirMedicationFixture->setId(new FHIRId());
        $processingResult = $this->fhirMedicationService->insert($this->fhirMedicationFixture);
        $this->assertTrue(
            $processingResult->isValid(),
            "Insert should succeed: " . json_encode($processingResult->getValidationMessages())
        );

        $dataResult = $this->firstDataRow($processingResult);
        $this->assertArrayHasKey('uuid', $dataResult);
        $this->assertIsString($dataResult['uuid']);
        $this->assertArrayHasKey('drug_id', $dataResult);
        $this->assertGreaterThan(0, $dataResult['drug_id']);
    }

    #[Test]
    public function testInsertMissingCodeReturnsValidationError(): void
    {
        // No code = no name/drug_code derivable, and `name` is NOT NULL with no useful default.
        $payload = $this->fhirMedicationFixture->jsonSerialize();
        unset($payload['id'], $payload['code']);
        $fixture = new FHIRMedication($payload);

        $processingResult = $this->fhirMedicationService->insert($fixture);
        $this->assertFalse($processingResult->isValid());
        $this->assertSame([], $processingResult->getData());
    }

    #[Test]
    public function testInsertWithUnknownCodeSystemIsRejected(): void
    {
        // A coding whose system OpenEMR cannot map has no TYPE: prefix to store it under, and
        // the read side derives the FHIR system from that prefix -- so storing the bare code
        // would hand it back claiming a system the caller never sent. The write is refused
        // instead. code.text is left in place: text asserts no code system, so accepting it
        // misattributes nothing, and this proves the refusal comes from the coding.
        $payload = $this->fhirMedicationFixture->jsonSerialize();
        unset($payload['id']);
        $code = $payload['code'] ?? [];
        $this->assertIsArray($code);
        $coding = $code['coding'] ?? [];
        $this->assertIsArray($coding);
        $this->assertArrayHasKey(0, $coding);
        $this->assertIsArray($coding[0]);
        $coding[0]['system'] = 'http://example.org/not-a-code-system-openemr-knows';
        $code['coding'] = $coding;
        $payload['code'] = $code;
        $fixture = new FHIRMedication($payload);

        $processingResult = $this->fhirMedicationService->insert($fixture);
        $this->assertFalse(
            $processingResult->isValid(),
            'A coding with an unmappable system should be refused, not stored as a bare code'
        );
        $this->assertSame([], $processingResult->getData());
        $messages = $processingResult->getValidationMessages();
        $this->assertIsArray($messages);
        $this->assertArrayHasKey('code', $messages);
    }

    #[Test]
    public function testUpdate(): void
    {
        $this->fhirMedicationFixture->setId(new FHIRId());
        $insertResult = $this->fhirMedicationService->insert($this->fhirMedicationFixture);
        $this->assertTrue(
            $insertResult->isValid(),
            "Insert should succeed: " . json_encode($insertResult->getValidationMessages())
        );

        $fhirId = $this->firstDataRow($insertResult)['uuid'];
        $this->assertIsString($fhirId);

        $payload = $this->fhirMedicationFixture->jsonSerialize();
        $payload['id'] = $fhirId;
        $code = $payload['code'] ?? [];
        $this->assertIsArray($code);
        $coding = $code['coding'] ?? [];
        $this->assertIsArray($coding);
        $this->assertArrayHasKey(0, $coding);
        $this->assertIsArray($coding[0]);
        $coding[0]['display'] = 'test-fixture-medication-001-updated';
        $code['coding'] = $coding;
        $code['text'] = 'test-fixture-medication-001-updated';
        $payload['code'] = $code;
        // status is the field asserted below: it maps to `drugs`.`active` on write and back to
        // active/inactive on read, with no lookup table or reference data in between.
        //
        // Two nearer-looking fields are deliberately not asserted. code.coding[].display is
        // rebuilt on read from the drug-code registry and only falls back to `drugs`.`name`
        // when the registry has no description, so the result depends on whether RxNorm data is
        // loaded. `form` is written by this branch but never read back: parseOpenEMRRecord()
        // builds the CodeableConcept and then discards it without calling setForm(), which
        // predates this branch -- so Medication.form is write-only until that is fixed.
        $payload['status'] = 'inactive';
        $updated = new FHIRMedication($payload);

        $actualResult = $this->fhirMedicationService->update($fhirId, $updated);
        $this->assertTrue(
            $actualResult->isValid(),
            "Update should succeed: " . json_encode($actualResult->getValidationMessages())
        );
        $this->assertNotEmpty($actualResult->getData());

        // Read back rather than trusting update()'s own answer: a service that accepted the
        // write and persisted none of it satisfies every assertion above.
        $readBack = $this->fhirMedicationService->getOne($fhirId);
        $this->assertTrue($readBack->isValid(), 'Read-back should succeed');
        $readRecords = $readBack->getData();
        $this->assertIsArray($readRecords);
        $this->assertArrayHasKey(0, $readRecords);
        $serialized = json_decode((string) json_encode($readRecords[0]), true);
        $this->assertIsArray($serialized);
        $this->assertSame(
            'inactive',
            $serialized['status'] ?? null,
            'Medication.status should be updated'
        );
    }

    #[Test]
    public function testUpdateWithBadUuid(): void
    {
        $actualResult = $this->fhirMedicationService->update('bad-uuid', $this->fhirMedicationFixture);
        $this->assertFalse($actualResult->isValid());
        $this->assertSame([], $actualResult->getData());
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
