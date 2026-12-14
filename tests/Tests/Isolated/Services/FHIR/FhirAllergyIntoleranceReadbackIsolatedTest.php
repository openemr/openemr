<?php

declare(strict_types=1);

/*
 * FHIR allergy reaction and note readback.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAllergyIntolerance;
use OpenEMR\FHIR\R4\FHIRElement\FHIRAllergyIntoleranceSeverity;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCodeableConcept;
use OpenEMR\FHIR\R4\FHIRElement\FHIRMarkdown;
use OpenEMR\FHIR\R4\FHIRElement\FHIRString;
use OpenEMR\FHIR\R4\FHIRResource\FHIRAllergyIntolerance\FHIRAllergyIntoleranceReaction;
use OpenEMR\Services\FHIR\FhirAllergyIntoleranceService;
use OpenEMR\Validators\ProcessingResult;
use PHPUnit\Framework\TestCase;

class FhirAllergyIntoleranceReadbackIsolatedTest extends TestCase
{
    public function testTextReactionAndNoteUseFhirPrimitiveTypes(): void
    {
        $service = (new \ReflectionClass(FhirAllergyIntoleranceService::class))->newInstanceWithoutConstructor();
        $resource = $service->parseOpenEMRRecord([
            'uuid' => '00000000-0000-4000-8000-000000000001',
            'title' => 'Test allergy',
            'outcome' => '0',
            'reaction' => 'Rash: itchy',
            'comments' => 'Test note',
        ]);

        $this->assertSame(FHIRString::class, get_class($resource->getReaction()[0]->getManifestation()[0]->getText()));
        $this->assertSame(FHIRMarkdown::class, get_class($resource->getNote()[0]->getText()));
        $json = json_encode($resource, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('"manifestation":[{"text":"Rash: itchy"}]', $json);
        $this->assertStringContainsString('"note":[{"text":"Test note"}]', $json);
    }

    public function testCodedReactionTitleUsesFhirString(): void
    {
        $service = (new \ReflectionClass(FhirAllergyIntoleranceService::class))->newInstanceWithoutConstructor();
        $resource = $service->parseOpenEMRRecord([
            'uuid' => '00000000-0000-4000-8000-000000000001',
            'title' => 'Test allergy',
            'outcome' => '0',
            'reaction' => ['247472004' => ['system' => 'http://snomed.info/sct', 'description' => 'Wheal']],
            'reaction_title' => 'Wheal',
        ]);

        $this->assertSame(FHIRString::class, get_class($resource->getReaction()[0]->getManifestation()[0]->getText()));
        $this->assertSame('Wheal', $resource->getReaction()[0]->getManifestation()[0]->getText()->getValue());
    }

    public function testUnassignedReactionIsNotExportedAsClinicalText(): void
    {
        $service = (new \ReflectionClass(FhirAllergyIntoleranceService::class))->newInstanceWithoutConstructor();
        $resource = $service->parseOpenEMRRecord([
            'uuid' => '00000000-0000-4000-8000-000000000001',
            'title' => 'Test allergy',
            'outcome' => '0',
            'reaction' => 'unassigned',
            'reaction_title' => 'Unassigned',
        ]);

        $json = json_encode($resource, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('"reaction":[{"manifestation":[{"coding":[', $json);
        $this->assertStringNotContainsString('"text":"Unassigned"', $json);
    }

    public function testObjectBuiltReactionIsParsedAndUnsupportedSeverityIsRejected(): void
    {
        $service = (new \ReflectionClass(FhirAllergyIntoleranceService::class))->newInstanceWithoutConstructor();
        $resource = new FHIRAllergyIntolerance();
        $concept = new FHIRCodeableConcept();
        $concept->setText(new FHIRString('Rash'));
        $reaction = new FHIRAllergyIntoleranceReaction();
        $reaction->addManifestation($concept);
        $resource->addReaction($reaction);

        $this->assertSame('Rash', $service->parseFhirResource($resource)['reaction']);

        $reaction->setSeverity(new FHIRAllergyIntoleranceSeverity(['value' => 'severe']));
        $result = $service->insert($resource);
        $messages = $result->getValidationMessages();
        $this->assertIsArray($messages);
        $this->assertArrayHasKey('reaction.severity', $messages);
    }

    public function testTextReactionLengthIsCheckedInCharacters(): void
    {
        $service = (new \ReflectionClass(FhirAllergyIntoleranceService::class))->newInstanceWithoutConstructor();
        $validate = new \ReflectionMethod($service, 'validateReactionInput');
        $valid = new FHIRAllergyIntolerance([
            'reaction' => [['manifestation' => [['text' => str_repeat('é', 255)]]]],
        ]);
        $tooLong = new FHIRAllergyIntolerance([
            'reaction' => [['manifestation' => [['text' => str_repeat('é', 256)]]]],
        ]);

        $this->assertNull($validate->invoke($service, $valid));
        $result = $validate->invoke($service, $tooLong);
        $this->assertInstanceOf(ProcessingResult::class, $result);
        $messages = $result->getValidationMessages();
        $this->assertIsArray($messages);
        $this->assertArrayHasKey('reaction.manifestation.text', $messages);
        $messages = $service->insert($tooLong)->getValidationMessages();
        $this->assertIsArray($messages);
        $this->assertArrayHasKey('reaction.manifestation.text', $messages);
        $messages = $service->update('00000000-0000-4000-8000-000000000001', $tooLong)->getValidationMessages();
        $this->assertIsArray($messages);
        $this->assertArrayHasKey('reaction.manifestation.text', $messages);
    }
}
