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

use OpenEMR\Services\FHIR\FhirMedicationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FhirMedicationServiceFormIsolatedTest extends TestCase
{
    private const NCI_SYSTEM = 'http://ncimeta.nci.nih.gov';

    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function formProvider(): array
    {
        return [
            'suspension' => ['1', 'C60928', 'suspension'],
            'tablet' => ['2', 'C42998', 'tablet'],
            'capsule' => ['3', 'C25158', 'capsule'],
            'ointment' => ['11', 'C42966', 'ointment'],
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

    public function testUnknownFormLeavesFormUnset(): void
    {
        $json = $this->parseToJson('0');

        $this->assertArrayNotHasKey('form', $json);
    }

    /**
     * Parses a minimal drugs row and returns the resource as decoded JSON.
     *
     * @return array<mixed>
     */
    private function parseToJson(string $form): array
    {
        // parseOpenEMRRecord() only maps the row, so the database-backed constructor is not needed
        $service = (new \ReflectionClass(FhirMedicationService::class))->newInstanceWithoutConstructor();
        $resource = $service->parseOpenEMRRecord([
            'uuid' => '11111111-2222-3333-4444-555555555555',
            'active' => '1',
            'form' => $form,
        ]);

        $json = json_decode(json_encode($resource, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($json);
        return $json;
    }
}
