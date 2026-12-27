<?php

/**
 * Isolated tests for drug strength, dose quantity, and SIG text in the FHIR prescription mappers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationDispense;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedicationRequest;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCodeableConcept;
use OpenEMR\FHIR\R4\FHIRElement\FHIRDateTime;
use OpenEMR\FHIR\R4\FHIRElement\FHIRDecimal;
use OpenEMR\FHIR\R4\FHIRElement\FHIRQuantity;
use OpenEMR\FHIR\R4\FHIRElement\FHIRString;
use OpenEMR\FHIR\R4\FHIRResource\FHIRDosage;
use OpenEMR\Services\FHIR\FhirMedicationRequestService;
use OpenEMR\Services\FHIR\MedicationDispense\FhirMedicationDispenseLocalDispensaryService;
use OpenEMR\Validators\ProcessingResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

#[Group('isolated')]
final class PrescriptionStrengthDoseQuantityTest extends TestCase
{
    /**
     * @return array<string, array{string, int|float|null}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function strengthProvider(): array
    {
        return [
            'whole number' => ['10', 10],
            'decimal' => ['2.5', 2.5],
            'exponent' => ['1e-3', 0.001],
            'beyond float range' => ['1e309', null],
            'decimal comma' => ['2,5', null],
            'ratio' => ['1:1000', null],
        ];
    }

    #[DataProvider('strengthProvider')]
    public function testMedicationRequestDoseKeepsStrengthValue(string $strength, int|float|null $expected): void
    {
        $service = (new ReflectionClass(FhirMedicationRequestService::class))->newInstanceWithoutConstructor();
        $request = new FHIRMedicationRequest();

        $service->populateDosageInstruction($request, $this->dataRecord($strength));

        $this->assertSame($expected, $this->doseQuantity($request->getDosageInstruction()[0])?->getValue());
    }

    #[DataProvider('strengthProvider')]
    public function testMedicationDispenseDoseKeepsStrengthValue(string $strength, int|float|null $expected): void
    {
        $service = (new ReflectionClass(FhirMedicationDispenseLocalDispensaryService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($service, 'mapDosageInstruction');

        $dosage = $method->invoke($service, $this->dataRecord($strength));

        $this->assertInstanceOf(FHIRDosage::class, $dosage);
        $this->assertSame($expected, $this->doseQuantity($dosage)?->getValue());
    }

    public function testEncounterSummaryShowsSigText(): void
    {
        // A text sig, no dose for "2,5", and a route with no coding.
        $dosage = $this->mappedDosage([
            'dosage' => 'Take as directed',
            'prescription_drug_size' => '2,5',
            'route_title' => '',
        ]);

        $this->assertSame('Take as directed', $this->summaryInstructions($dosage));
    }

    public function testEncounterSummaryShowsFhirStringSigText(): void
    {
        // The generated model types Dosage.text as an FHIRString, so callers other than the mapper may set one.
        $dosage = (new FHIRDosage())->setText(new FHIRString('One tablet at bedtime'));

        $this->assertSame('One tablet at bedtime', $this->summaryInstructions($dosage));
    }

    public function testEncounterSummaryBuildsNarrativeWithoutSig(): void
    {
        // A numeric dosage sets no text, so the summary describes the structured dose.
        $dosage = $this->mappedDosage([
            'dosage' => '1',
            'prescription_drug_size' => '10',
            'unit_title' => 'mg',
            'route_title' => 'oral',
        ]);

        $this->assertMatchesRegularExpression('/^Dose: 10 mg +via oral$/', $this->summaryInstructions($dosage));
    }

    /**
     * @param array<string, string> $dataRecord
     */
    private function mappedDosage(array $dataRecord): FHIRDosage
    {
        $mapper = (new ReflectionClass(FhirMedicationDispenseLocalDispensaryService::class))->newInstanceWithoutConstructor();
        $dosage = (new ReflectionMethod($mapper, 'mapDosageInstruction'))->invoke($mapper, $dataRecord);
        $this->assertInstanceOf(FHIRDosage::class, $dosage);
        return $dosage;
    }

    private function summaryInstructions(FHIRDosage $dosage): string
    {
        $dispense = new FHIRMedicationDispense();
        $dispense->addDosageInstruction($dosage);
        $dispense->setMedicationCodeableConcept((new FHIRCodeableConcept())->setText(new FHIRString('Amoxicillin')));
        $dispense->setQuantity((new FHIRQuantity())->setValue(new FHIRDecimal(30)));
        $dispense->setWhenHandedOver(new FHIRDateTime('2026-12-09'));
        $result = new ProcessingResult();
        $result->addData($dispense);
        $service = $this->createPartialMock(FhirMedicationDispenseLocalDispensaryService::class, ['getAll']);
        $service->method('getAll')->willReturn($result);

        $summary = $service->getDispensedMedicationSummaryForEncounter('patient-uuid', 'encounter-uuid');

        $this->assertCount(1, $summary);
        $this->assertIsArray($summary[0]);
        $instructions = $summary[0]['dosageInstructions'] ?? null;
        $this->assertIsString($instructions);
        return $instructions;
    }

    /**
     * @return array<string, string>
     */
    private function dataRecord(string $strength): array
    {
        return [
            'dosage' => '1',
            'prescription_drug_size' => $strength,
            'route_title' => '',
        ];
    }

    private function doseQuantity(FHIRDosage $dosage): ?FHIRQuantity
    {
        return ($dosage->getDoseAndRate()[0] ?? null)?->getDoseQuantity();
    }
}
