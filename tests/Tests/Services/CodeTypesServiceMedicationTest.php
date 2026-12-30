<?php

/**
 * Tests for the code-type lists of the medication search on the issue form
 * (CodeTypesService::getAllMedicationCodeTypes(), getMedicationSearchCodeTypes(), getIssueSelectableCodeTypes()).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\CodeTypes\CodeTypeRegistry;
use OpenEMR\Services\CodeTypesService;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class CodeTypesServiceMedicationTest extends TestCase
{
    private CodeTypesService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CodeTypesService();
    }

    protected function tearDown(): void
    {
        CodeTypeRegistry::reset();
        parent::tearDown();
    }

    /**
     * @param array<string, array<string, mixed>> $codeTypes
     */
    private function seedCodeTypes(array $codeTypes): void
    {
        (new ReflectionProperty(CodeTypeRegistry::class, 'codeTypes'))
            ->setValue(null, $codeTypes);
    }

    public function testAllMedicationCodeTypesIncludesDrugAndClinicalTermTypes(): void
    {
        $types = $this->service->getAllMedicationCodeTypes();

        $this->assertContains('RXCUI', $types);
        $this->assertContains('SNOMED-CT', $types);
    }

    public function testMedicationSearchCodeTypesListsActiveTypesWithRxcuiFirst(): void
    {
        $this->seedCodeTypes([
            'VALUESET' => ['active' => 1, 'label' => 'Value Set', 'drug' => 1, 'term' => 1, 'diag' => 0],
            'RXCUI' => ['active' => 1, 'label' => 'RxNorm Concept', 'drug' => 1, 'term' => 0, 'diag' => 0],
            'SNOMED-CT' => ['active' => 0, 'label' => 'SNOMED CT', 'drug' => 0, 'term' => 1, 'diag' => 0],
            'ICD10' => ['active' => 1, 'label' => 'ICD10', 'drug' => 0, 'term' => 0, 'diag' => 1],
        ]);

        $this->assertSame(
            ['RXCUI' => 'RxNorm Concept', 'VALUESET' => 'Value Set'],
            $this->service->getMedicationSearchCodeTypes()
        );
        // An inactive system is left out of the search but stays in the list used to replace an old coding.
        $this->assertContains('SNOMED-CT', $this->service->getAllMedicationCodeTypes());
    }

    public function testIssueSelectableCodeTypesCoverDiagnosisDrugAndClinicalTermOnly(): void
    {
        $this->seedCodeTypes([
            'ICD10' => ['active' => 1, 'diag' => 1, 'drug' => 0, 'term' => 0],
            'RXCUI' => ['active' => 1, 'diag' => 0, 'drug' => 1, 'term' => 0],
            'CPT4' => ['active' => 1, 'diag' => 0, 'drug' => 0, 'term' => 0, 'proc' => 1],
            'LOINC' => ['active' => 0, 'diag' => 0, 'drug' => 0, 'term' => 1],
        ]);

        $this->assertSame(['ICD10', 'RXCUI'], $this->service->getIssueSelectableCodeTypes());
    }
}
