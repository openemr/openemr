<?php

/**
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
class PrescriptionStrengthDoseQuantityTest extends TestCase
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

        $this->assertSame($expected, $this->doseValue($request->getDosageInstruction()[0]));
    }

    #[DataProvider('strengthProvider')]
    public function testMedicationDispenseDoseKeepsStrengthValue(string $strength, int|float|null $expected): void
    {
        $service = (new ReflectionClass(FhirMedicationDispenseLocalDispensaryService::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($service, 'mapDosageInstruction');

        $dosage = $method->invoke($service, $this->dataRecord($strength));

        $this->assertInstanceOf(FHIRDosage::class, $dosage);
        $this->assertSame($expected, $this->doseValue($dosage));
    }

    public function testEncounterSummaryToleratesDosageWithoutDose(): void
    {
        $mapper = (new ReflectionClass(FhirMedicationDispenseLocalDispensaryService::class))->newInstanceWithoutConstructor();
        // The mapper's own dosage: a text sig, no dose for "2,5", and a route with no coding.
        $dosage = (new ReflectionMethod($mapper, 'mapDosageInstruction'))->invoke($mapper, [
            'dosage' => 'Take as directed',
            'prescription_drug_size' => '2,5',
            'route_title' => '',
        ]);
        $this->assertInstanceOf(FHIRDosage::class, $dosage);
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

    private function doseValue(FHIRDosage $dosage): mixed
    {
        $doseAndRate = $dosage->getDoseAndRate();
        if ($doseAndRate === []) {
            return null;
        }
        return $doseAndRate[0]->getDoseQuantity()->getValue();
    }
}
