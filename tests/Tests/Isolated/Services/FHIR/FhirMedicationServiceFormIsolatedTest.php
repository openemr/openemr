<?php

/**
 * Isolated tests for mapping drugs.form onto FHIR Medication.form.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    slvs26 <295205420+slvs26@users.noreply.github.com>
 * @copyright Copyright (c) 2026 slvs26 <295205420+slvs26@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRMedication;
use OpenEMR\Services\FHIR\FhirMedicationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FhirMedicationServiceFormIsolatedTest extends TestCase
{
    private const NCI_SYSTEM = 'http://ncicb.nci.nih.gov/xml/owl/EVS/Thesaurus.owl';

    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function formProvider(): array
    {
        return [
            'suspension' => ['1', 'C42994', 'suspension'],
            'tablet' => ['2', 'C42998', 'tablet'],
            'capsule' => ['3', 'C25158', 'capsule'],
            'solution' => ['4', 'C42986', 'solution'],
            'inhalation' => ['8', 'C42944', 'inhalation'],
            'cream' => ['10', 'C28944', 'cream'],
            'ointment' => ['11', 'C42966', 'ointment'],
        ];
    }

    /**
     * drugs.form choices that are dosing units rather than pharmaceutical forms.
     *
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unitProvider(): array
    {
        return [
            'tsp' => ['5'],
            'ml' => ['6'],
            'units' => ['7'],
            'gtts' => ['9'],
            'puff' => ['12'],
        ];
    }

    #[DataProvider('formProvider')]
    public function testKnownFormIsReturned(string $form, string $code, string $display): void
    {
        $json = $this->parseToJson($form);

        $medicationForm = $json['form'] ?? null;
        $this->assertIsArray($medicationForm, 'Medication.form must be set for drugs.form ' . $form);
        $codings = $medicationForm['coding'] ?? null;
        $this->assertIsArray($codings);
        $this->assertCount(1, $codings);
        $coding = $codings[0] ?? null;
        $this->assertIsArray($coding);
        $this->assertSame(self::NCI_SYSTEM, $coding['system'] ?? null);
        $this->assertSame($code, $coding['code'] ?? null);
        $this->assertSame($display, $coding['display'] ?? null);
    }

    #[DataProvider('formProvider')]
    public function testKnownFormSurvivesARoundTrip(string $form): void
    {
        // A client sends the read response back unchanged; PUT builds the resource from the
        // decoded body, as here.
        $resource = new FHIRMedication($this->parseToJson($form));

        $this->assertSame($form, $this->service()->parseFhirResource($resource)['form'] ?? null);
    }

    #[DataProvider('unitProvider')]
    public function testDosingUnitLeavesFormUnset(string $form): void
    {
        $json = $this->parseToJson($form);

        // An update built from this response then leaves drugs.form as it is, so puff is not
        // rewritten as inhalation.
        $this->assertArrayNotHasKey('form', $json);
    }

    public function testUnknownFormLeavesFormUnset(): void
    {
        $json = $this->parseToJson('0');

        $this->assertArrayNotHasKey('form', $json);
    }

    private function service(): FhirMedicationService
    {
        // parseOpenEMRRecord() and parseFhirResource() only map data, so the database-backed
        // constructor is not needed
        return (new \ReflectionClass(FhirMedicationService::class))->newInstanceWithoutConstructor();
    }

    /**
     * @return array<string, string>
     */
    private function drugRow(string $form): array
    {
        return [
            'uuid' => '11111111-2222-3333-4444-555555555555',
            'active' => '1',
            'form' => $form,
        ];
    }

    /**
     * Parses a minimal drugs row and returns the resource as decoded JSON.
     *
     * @return array<mixed>
     */
    private function parseToJson(string $form): array
    {
        $resource = $this->service()->parseOpenEMRRecord($this->drugRow($form));

        $json = json_decode(json_encode($resource, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($json);
        return $json;
    }
}
