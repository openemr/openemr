<?php

/**
 * FHIR allergy reaction and note readback.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR Contributors
 * @copyright Copyright (c) 2026 OpenEMR Contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRAllergyIntolerance;
use OpenEMR\FHIR\R4\FHIRElement\FHIRAllergyIntoleranceSeverity;
use OpenEMR\FHIR\R4\FHIRElement\FHIRCodeableConcept;
use OpenEMR\FHIR\R4\FHIRElement\FHIRMarkdown;
use OpenEMR\FHIR\R4\FHIRElement\FHIRString;
use OpenEMR\FHIR\R4\FHIRResource\FHIRAllergyIntolerance\FHIRAllergyIntoleranceReaction;
use OpenEMR\RestControllers\FHIR\FhirGenericRestController;
use OpenEMR\Services\FHIR\FhirAllergyIntoleranceService;
use OpenEMR\Services\FHIR\FhirAllergyValidationResult;
use OpenEMR\Validators\ProcessingResult;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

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
        $validate = new \ReflectionMethod($service, 'validateAllergyWriteInput');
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

    public function testAmbiguousTextReactionsAreRejectedOnInsertAndUpdate(): void
    {
        $service = (new \ReflectionClass(FhirAllergyIntoleranceService::class))->newInstanceWithoutConstructor();
        foreach (['unassigned', 'Rash:itchy'] as $text) {
            $resource = new FHIRAllergyIntolerance([
                'reaction' => [['manifestation' => [['text' => $text]]]],
            ]);
            foreach ([$service->insert($resource), $service->update('test-id', $resource)] as $result) {
                $messages = $result->getValidationMessages();
                $this->assertIsArray($messages);
                $this->assertArrayHasKey('reaction.manifestation.text', $messages);
            }
        }
    }

    public function testEncodedReactionLengthIsCheckedBeforeInsertAndUpdate(): void
    {
        $service = (new \ReflectionClass(FhirAllergyIntoleranceService::class))->newInstanceWithoutConstructor();
        $validate = new \ReflectionMethod($service, 'validateStoredReaction');
        $this->assertNull($validate->invoke($service, ['reaction' => str_repeat('x', 255)]));

        $record = ['reaction' => str_repeat('x', 256)];
        $insert = new \ReflectionMethod($service, 'insertOpenEMRRecord');
        $update = new \ReflectionMethod($service, 'updateOpenEMRRecord');
        foreach ([$insert->invoke($service, $record), $update->invoke($service, 'test-id', $record)] as $result) {
            $this->assertInstanceOf(ProcessingResult::class, $result);
            $messages = $result->getValidationMessages();
            $this->assertIsArray($messages);
            $this->assertArrayHasKey('reaction.manifestation', $messages);
        }
    }

    public function testUnrepresentableReactionCodingsAreRejectedOnBothWritePaths(): void
    {
        $service = (new \ReflectionClass(FhirAllergyIntoleranceService::class))->newInstanceWithoutConstructor();
        $snomed = 'http://snomed.info/sct';
        $cases = [
            [['system' => 'https://example.org/unknown', 'code' => '123']],
            [['code' => '123']],
            [['system' => $snomed]],
            [['system' => $snomed, 'code' => '0']],
            [['system' => $snomed, 'code' => 'wrong:123']],
            [['system' => $snomed, 'code' => '123;456']],
            [['system' => $snomed, 'code' => '123'], ['system' => 'http://loinc.org', 'code' => '123']],
            [['system' => 'http://hl7.org/fhir/sid/icd-10', 'code' => 'A01']],
        ];
        foreach ($cases as $codings) {
            $resource = new FHIRAllergyIntolerance([
                'reaction' => [['manifestation' => [['coding' => $codings]]]],
            ]);
            foreach ([$service->insert($resource), $service->update('test-id', $resource)] as $result) {
                $messages = $result->getValidationMessages();
                $this->assertIsArray($messages);
                $this->assertArrayHasKey('reaction.manifestation.coding', $messages);
            }
        }
    }

    public function testUnsupportedReactionDetailsAreRejectedOnBothWritePaths(): void
    {
        $service = (new \ReflectionClass(FhirAllergyIntoleranceService::class))->newInstanceWithoutConstructor();
        $details = [
            'substance' => ['text' => 'Peanut'],
            'description' => 'Severe rash',
            'onset' => '2025-01-01',
            'exposureRoute' => ['text' => 'Inhaled'],
            'note' => [['text' => 'After exposure']],
        ];
        foreach ($details as $field => $value) {
            $resource = new FHIRAllergyIntolerance([
                'reaction' => [['manifestation' => [['text' => 'Rash']], $field => $value]],
            ]);
            foreach ([$service->insert($resource), $service->update('test-id', $resource)] as $result) {
                $messages = $result->getValidationMessages();
                $this->assertIsArray($messages);
                $this->assertArrayHasKey('reaction.' . $field, $messages);
            }
        }
    }

    public function testRepresentableReactionCodingIsAcceptedAndEncoded(): void
    {
        $service = (new \ReflectionClass(FhirAllergyIntoleranceService::class))->newInstanceWithoutConstructor();
        $resource = new FHIRAllergyIntolerance([
            'reaction' => [['manifestation' => [['coding' => [
                ['system' => 'http://snomed.info/sct', 'code' => '247472004'],
            ]]]]],
        ]);
        $validate = new \ReflectionMethod($service, 'validateAllergyWriteInput');
        $this->assertNull($validate->invoke($service, $resource));
        $this->assertSame('SNOMED-CT:247472004', $service->parseFhirResource($resource)['reaction']);
    }

    public function testReactionWriteErrorProducesElementSpecificOperationOutcome(): void
    {
        $controller = (new \ReflectionClass(FhirGenericRestController::class))->newInstanceWithoutConstructor();
        $handle = new \ReflectionMethod($controller, 'handleWriteResult');
        $service = (new \ReflectionClass(FhirAllergyIntoleranceService::class))->newInstanceWithoutConstructor();
        $resource = new FHIRAllergyIntolerance([
            'reaction' => [['severity' => 'severe', 'manifestation' => [['text' => 'Rash']]]],
        ]);
        $results = [201 => $service->insert($resource), 200 => $service->update('test-id', $resource)];
        foreach ($results as $successStatus => $result) {
            $this->assertInstanceOf(FhirAllergyValidationResult::class, $result);
            $response = $handle->invoke($controller, $result, $successStatus);
            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(400, $response->getStatusCode());
            $content = $response->getContent();
            $this->assertIsString($content);
            $body = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($body);
            $this->assertSame('OperationOutcome', $body['resourceType'] ?? null);
            $issues = $body['issue'] ?? null;
            $this->assertIsArray($issues);
            $issue = $issues[0] ?? null;
            $this->assertIsArray($issue);
            $this->assertSame('invalid', $issue['code'] ?? null);
            $this->assertSame('error', $issue['severity'] ?? null);
            $this->assertSame(['AllergyIntolerance.reaction.severity'], $issue['expression'] ?? null);
            $details = $issue['details'] ?? null;
            $this->assertIsArray($details);
            $this->assertSame(
                'AllergyIntolerance.reaction.severity is not supported',
                $details['text'] ?? null
            );
        }
    }

    public function testUnsupportedNotesAreRejectedOnBothWritePaths(): void
    {
        $service = (new \ReflectionClass(FhirAllergyIntoleranceService::class))->newInstanceWithoutConstructor();
        $controller = (new \ReflectionClass(FhirGenericRestController::class))->newInstanceWithoutConstructor();
        $handle = new \ReflectionMethod($controller, 'handleWriteResult');
        $cases = [
            [['text' => 'First'], ['text' => 'Second']],
            [['text' => 'Note', 'authorString' => 'Clinician']],
            [['text' => 'Note', 'time' => '2025-01-01T12:00:00Z']],
        ];
        foreach ($cases as $notes) {
            $resource = new FHIRAllergyIntolerance(['note' => $notes]);
            foreach ([$service->insert($resource), $service->update('test-id', $resource)] as $result) {
                $messages = $result->getValidationMessages();
                $this->assertIsArray($messages);
                $this->assertArrayHasKey('note', $messages);
                $response = $handle->invoke($controller, $result, 201);
                $this->assertInstanceOf(Response::class, $response);
                $this->assertSame(400, $response->getStatusCode());
                $content = $response->getContent();
                $this->assertIsString($content);
                $body = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
                $this->assertIsArray($body);
                $issues = $body['issue'] ?? null;
                $this->assertIsArray($issues);
                $issue = $issues[0] ?? null;
                $this->assertIsArray($issue);
                $this->assertSame(['AllergyIntolerance.note'], $issue['expression'] ?? null);
            }
        }

        $resource = new FHIRAllergyIntolerance(['note' => [['text' => 'One note']]]);
        $validate = new \ReflectionMethod($service, 'validateAllergyWriteInput');
        $this->assertNull($validate->invoke($service, $resource));
        $this->assertSame('One note', $service->parseFhirResource($resource)['comments']);
    }
}
