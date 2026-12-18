<?php

/**
 * What a FHIR Task create or update may say: the code sets, the reference
 * types, a Patient owner, the parent task, the inputs and outputs, the
 * statuses a task can't leave, and If-Match.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    anun333 <anun333@posteo.net>
 * @copyright Copyright (c) 2026 anun333 <anun333@posteo.net>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\FHIR;

use OpenEMR\RestControllers\FHIR\FhirTaskRestController;
use OpenEMR\Services\FHIR\FhirTaskService;
use OpenEMR\Services\FHIR\FhirTaskWriteRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class FhirTaskWriteRulesTest extends TestCase
{
    private const PATIENT = '95e8d830-3068-48cf-930a-2fefb18c2bcf';
    private const REQUEST = '95e9d3fb-fe7b-448a-aa60-d40b11b486a5';
    private const ORG = '95f0a1c2-7d3e-4b5f-8a9c-0e1d2f3a4b5c';
    private const PARENT = '9f1c2a5e-3b7d-4c8e-a1f0-2d6b8e4c7a19';
    private const RESPONSE = '96b2c3d4-e5f6-4a71-9b8c-0d1e2f3a4b5c';

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function task(array $changes = []): array
    {
        return array_merge([
            'resourceType' => 'Task',
            'status' => 'requested',
            'intent' => 'order',
            'priority' => 'routine',
            'code' => ['coding' => [['system' => FhirTaskService::TASK_CODE_SYSTEM, 'code' => 'fulfill']]],
            'description' => 'Medically tailored meals',
            'statusReason' => ['text' => 'Waiting on the organization'],
            'for' => ['reference' => 'Patient/' . self::PATIENT],
            'focus' => ['reference' => 'ServiceRequest/' . self::REQUEST],
            'owner' => ['reference' => 'Organization/' . self::ORG],
            'requester' => ['reference' => 'Practitioner/' . self::ORG],
            'partOf' => [['reference' => 'Task/' . self::PARENT]],
        ], $changes);
    }

    public function testAFullBodyBecomesTheTasksFields(): void
    {
        $read = FhirTaskWriteRules::read(self::task(['authoredOn' => '2026-10-17T09:30:00Z']));
        $this->assertSame([], $read['errors']);
        $this->assertSame(self::PATIENT, $read['puuid']);
        $fields = $read['fields'];
        $this->assertSame('requested', $fields['status']);
        $this->assertSame('order', $fields['intent']);
        $this->assertSame('routine', $fields['priority']);
        $this->assertSame('fulfill', $fields['code']);
        $this->assertSame(FhirTaskService::TASK_CODE_SYSTEM, $fields['code_system']);
        $this->assertSame('Medically tailored meals', $fields['description']);
        $this->assertSame('Waiting on the organization', $fields['status_reason']);
        $this->assertSame(['ServiceRequest', self::REQUEST], [$fields['focus_type'], $fields['focus_uuid']]);
        $this->assertSame(['Organization', self::ORG], [$fields['owner_type'], $fields['owner_uuid']]);
        $this->assertSame(['Practitioner', self::ORG], [$fields['requester_type'], $fields['requester_uuid']]);
        $this->assertSame(self::PARENT, $fields['part_of_uuid']);
        $this->assertMatchesRegularExpression('/^2026-10-1[67] \d\d:\d\d:\d\d$/', (string)$fields['authored_on'], 'in the server\'s time zone');
    }

    /**
     * A PUT that leaves an element out clears it, except the due date: a client that doesn't send
     * Task.restriction, written before OpenEMR kept one, leaves the date staff set (#15721).
     */
    public function testLeftOutElementsAreClearedNotKept(): void
    {
        // A PUT replaces the task: an element the body leaves out becomes empty.
        $read = FhirTaskWriteRules::read(['status' => 'accepted', 'intent' => 'order', 'for' => ['reference' => 'Patient/' . self::PATIENT]]);
        $this->assertSame([], $read['errors']);
        foreach (['priority', 'code', 'code_system', 'description', 'status_reason', 'business_status', 'focus_type', 'focus_uuid', 'owner_uuid', 'requester_uuid', 'part_of_uuid', 'authored_on'] as $column) {
            $this->assertArrayHasKey($column, $read['fields']);
            $this->assertNull($read['fields'][$column], $column);
        }
        $this->assertArrayNotHasKey('due_date', $read['fields'], 'without Task.restriction the due date is left as it is');
        $this->assertSame([[], []], [$read['inputs'], $read['outputs']], 'and so do its inputs and outputs');

        $cleared = FhirTaskWriteRules::read(self::task(['restriction' => []]));
        $this->assertArrayHasKey('due_date', $cleared['fields']);
        $this->assertNull($cleared['fields']['due_date'], 'a restriction without an end clears it');
    }

    /** A restriction or period that isn't an object is refused, and leaves the due date as it is. */
    public function testAMalformedRestrictionIsRefusedNotReadAsNoDueDate(): void
    {
        $lists = [[['period' => ['end' => '2026-12-10']]], ['period' => [['end' => '2026-12-10']]]];
        foreach (['oops', ['period' => 'oops'], ...$lists] as $restriction) {
            $read = FhirTaskWriteRules::read(self::task(['restriction' => $restriction]));
            $this->assertArrayHasKey('restriction', $read['errors']);
            $this->assertArrayNotHasKey('due_date', $read['fields']);
        }
        // [] is how an empty object decodes: an empty restriction still clears the date.
        $empty = FhirTaskWriteRules::read(self::task(['restriction' => []]));
        $this->assertArrayNotHasKey('restriction', $empty['errors']);
        $this->assertNull($empty['fields']['due_date']);
    }

    /**
     * Task.restriction.period.end is when the work is due: a date alone means by the end of that day,
     * and a dateTime is kept in the server's time zone (#15721).
     */
    public function testTheDueDateIsTheRestrictionPeriodsEnd(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Asia/Kolkata');
        try {
            $date = FhirTaskWriteRules::read(self::task(['restriction' => ['period' => ['end' => '2026-12-10']]]));
            $this->assertSame([], $date['errors']);
            $this->assertSame('2026-12-10 23:59:59', $date['fields']['due_date']);

            $dateTime = FhirTaskWriteRules::read(self::task(['restriction' => ['period' => ['end' => '2026-12-10T15:00:00Z']]]));
            $this->assertSame([], $dateTime['errors']);
            $this->assertSame('2026-12-10 20:30:00', $dateTime['fields']['due_date'], 'in the server\'s time zone, half hours included');
        } finally {
            date_default_timezone_set($zone);
        }

        $bad = FhirTaskWriteRules::read(self::task(['restriction' => ['period' => ['end' => '2026-02-30']]]));
        $this->assertArrayHasKey('restriction', $bad['errors']);
        $this->assertNull($bad['fields']['due_date']);

        $noEnd = FhirTaskWriteRules::read(self::task(['restriction' => ['period' => ['start' => '2026-12-01']]]));
        $this->assertSame([], $noEnd['errors']);
        $this->assertNull($noEnd['fields']['due_date'], 'only the end of the period is a due date');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function faults(): array
    {
        return [
            'unknown status' => [['status' => 'done'], 'status'],
            'missing intent' => [['intent' => null], 'intent'],
            'unknown priority' => [['priority' => 'whenever'], 'priority'],
            'a code from another system' => [['code' => ['coding' => [['system' => 'http://example.org', 'code' => 'fulfill']]]], 'code'],
            'a code task-code lacks' => [['code' => ['coding' => [['system' => FhirTaskService::TASK_CODE_SYSTEM, 'code' => 'complete']]]], 'code'],
            'the questionnaire code under task-code' => [['code' => ['coding' => [['system' => FhirTaskService::TASK_CODE_SYSTEM, 'code' => 'complete-questionnaire']]]], 'code'],
            'a task-code code under the SDC' => [['code' => ['coding' => [['system' => FhirTaskService::SDC_TEMP_SYSTEM, 'code' => 'fulfill']]]], 'code'],
            'no patient' => [['for' => null], 'for'],
            'for a group' => [['for' => ['reference' => 'Group/' . self::PATIENT]], 'for'],
            'not a uuid' => [['for' => ['reference' => 'Patient/123']], 'for'],
            'focus on a patient' => [['focus' => ['reference' => 'Patient/' . self::PATIENT]], 'focus'],
            'owned by a device' => [['owner' => ['reference' => 'Device/' . self::ORG]], 'owner'],
            'owned by another patient' => [['owner' => ['reference' => 'Patient/' . self::ORG]], 'owner'],
            'requested by a related person' => [['requester' => ['reference' => 'RelatedPerson/' . self::ORG]], 'requester'],
            'requested by another patient' => [['requester' => ['reference' => 'Patient/' . self::ORG]], 'requester'],
            'two parents' => [['partOf' => [['reference' => 'Task/' . self::PARENT], ['reference' => 'Task/' . self::REQUEST]]], 'partOf'],
            'a parent that is not a task' => [['partOf' => [['reference' => 'ServiceRequest/' . self::REQUEST]]], 'partOf'],
            'authoredOn not a dateTime' => [['authoredOn' => 'yesterday'], 'authoredOn'],
            'output not a list' => [['output' => ['type' => ['text' => 'Response'], 'valueReference' => ['reference' => 'QuestionnaireResponse/' . self::RESPONSE]]], 'output'],
            'an output with no type' => [['output' => [['valueReference' => ['reference' => 'QuestionnaireResponse/' . self::RESPONSE]]]], 'output[0]'],
            'an output type coding with no system' => [['output' => [['type' => ['coding' => [['code' => 'questionnaire-response']]], 'valueReference' => ['reference' => 'QuestionnaireResponse/' . self::RESPONSE]]]], 'output[0]'],
            'an output type of blank text' => [['output' => [['type' => ['text' => ' '], 'valueString' => 'x']]], 'output[0]'],
            'an input type coding with a system and no code, beside text' => [['input' => [['type' => ['text' => 'Questionnaire', 'coding' => [['system' => FhirTaskService::SDC_TEMP_SYSTEM]]], 'valueCanonical' => 'https://example.org/Questionnaire/phq-9']]], 'input[0]'],
            'an input type coding with only a display' => [['input' => [['type' => ['text' => 'Questionnaire', 'coding' => [['display' => 'Questionnaire']]], 'valueCanonical' => 'https://example.org/Questionnaire/phq-9']]], 'input[0]'],
            'an input type coding with a blank code' => [['input' => [['type' => ['coding' => [['system' => FhirTaskService::SDC_TEMP_SYSTEM, 'code' => ' ']]], 'valueString' => 'x']]], 'input[0]'],
            'an output that is a Condition' => [['output' => [['type' => ['text' => 'Finding'], 'valueReference' => ['reference' => 'Condition/' . self::RESPONSE]]]], 'output[0]'],
            'an output that is a yes or no' => [['output' => [['type' => ['text' => 'Done'], 'valueBoolean' => true]]], 'output[0]'],
            'an output that is a canonical' => [['output' => [['type' => ['text' => 'Form'], 'valueCanonical' => 'https://example.org/Questionnaire/phq-9']]], 'output[0]'],
            'an output with two values' => [['output' => [['type' => ['text' => 'Contact'], 'valueString' => 'Tuesday', 'valueMarkdown' => 'Tuesday']]], 'output[0]'],
            'an output string with nothing in it' => [['output' => [['type' => ['text' => 'Contact'], 'valueString' => '  ']]], 'output[0]'],
            'an output longer than the limit' => [['output' => [['type' => ['text' => 'Notes'], 'valueMarkdown' => str_repeat('a', FhirTaskWriteRules::MAX_TEXT + 1)]]], 'output[0]'],
            'an output code with no system' => [['output' => [['type' => ['text' => 'Done'], 'valueCodeableConcept' => ['coding' => [['code' => 'food-delivered']]]]]], 'output[0]'],
            'an output code with only a display, beside text' => [['output' => [['type' => ['text' => 'Done'], 'valueCodeableConcept' => ['text' => 'Food delivered', 'coding' => [['display' => 'Food delivered']]]]]], 'output[0]'],
            'an output concept of blank text' => [['output' => [['type' => ['text' => 'Done'], 'valueCodeableConcept' => ['text' => "\t "]]]], 'output[0]'],
            'input not a list' => [['input' => ['type' => ['text' => 'Form'], 'valueCanonical' => 'https://example.org/Questionnaire/phq-9']], 'input'],
            'an input that is a Patient' => [['input' => [['type' => ['text' => 'Contact'], 'valueReference' => ['reference' => 'Patient/' . self::PATIENT]]]], 'input[0]'],
            'an input url that is not a url' => [['input' => [['type' => ['text' => 'Form'], 'valueUrl' => 'the clinic website']]], 'input[0]'],
            'an input canonical with a space' => [['input' => [['type' => ['text' => 'Form'], 'valueCanonical' => 'https://example.org/Questionnaire/phq 9']]], 'input[0]'],
            'an output type text longer than its column' => [['output' => [['type' => ['text' => str_repeat('t', FhirTaskWriteRules::MAX_SYSTEM + 1)], 'valueString' => 'Tuesday']]], 'output[0]'],
            'an input type system longer than its column' => [['input' => [['type' => ['coding' => [['system' => 'https://example.org/' . str_repeat('s', FhirTaskWriteRules::MAX_SYSTEM), 'code' => 'x']]], 'valueString' => 'x']]], 'input[0]'],
            'an input type code longer than its column' => [['input' => [['type' => ['coding' => [['system' => 'https://example.org', 'code' => str_repeat('c', FhirTaskWriteRules::MAX_CODE + 1)]]], 'valueString' => 'x']]], 'input[0]'],
            'an output code system longer than its column' => [['output' => [['type' => ['text' => 'Done'], 'valueCodeableConcept' => ['coding' => [['system' => 'https://example.org/' . str_repeat('s', FhirTaskWriteRules::MAX_SYSTEM), 'code' => 'food-delivered']]]]]], 'output[0]'],
            'an output code longer than its column' => [['output' => [['type' => ['text' => 'Done'], 'valueCodeableConcept' => ['coding' => [['system' => 'https://example.org', 'code' => str_repeat('c', FhirTaskWriteRules::MAX_CODE + 1)]]]]]], 'output[0]'],
            'an output concept text longer than the limit' => [['output' => [['type' => ['text' => 'Done'], 'valueCodeableConcept' => ['text' => str_repeat('a', FhirTaskWriteRules::MAX_TEXT + 1)]]]], 'output[0]'],
            'two codings in Task.code' => [['code' => ['coding' => [
                ['system' => FhirTaskService::TASK_CODE_SYSTEM, 'code' => 'fulfill'],
                ['system' => 'http://example.org/local', 'code' => 'meals'],
            ]]], 'code'],
            'an input type with two codings' => [['input' => [['type' => ['coding' => [
                ['system' => 'https://example.org', 'code' => 'form'],
                ['system' => 'https://example.org/other', 'code' => 'form'],
            ]], 'valueString' => 'x']]], 'input[0]'],
            'an output code with two codings' => [['output' => [['type' => ['text' => 'Done'], 'valueCodeableConcept' => ['coding' => [
                ['system' => 'http://example.org/activities', 'code' => 'food-delivered'],
                ['system' => 'http://example.org/other', 'code' => 'delivered'],
            ]]]]], 'output[0]'],
            'an output reference display longer than its column' => [['output' => [['type' => ['text' => 'Response'], 'valueReference' => [
                'reference' => 'QuestionnaireResponse/' . self::RESPONSE, 'display' => str_repeat('d', FhirTaskWriteRules::MAX_SYSTEM + 1),
            ]]]], 'output[0]'],
            'an input type display longer than its column' => [['input' => [['type' => ['coding' => [
                ['system' => 'https://example.org', 'code' => 'form', 'display' => str_repeat('d', FhirTaskWriteRules::MAX_SYSTEM + 1)],
            ]], 'valueString' => 'x']]], 'input[0]'],
            'a statusReason longer than its column' => [['statusReason' => ['text' => str_repeat('r', FhirTaskWriteRules::MAX_SYSTEM + 1)]], 'statusReason'],
            'a statusReason display longer than its column' => [['statusReason' => ['coding' => [
                ['system' => 'https://example.org', 'code' => 'r', 'display' => str_repeat('r', FhirTaskWriteRules::MAX_SYSTEM + 1)],
            ]]], 'statusReason'],
            'a businessStatus longer than its column' => [['businessStatus' => ['text' => str_repeat('b', FhirTaskWriteRules::MAX_SYSTEM + 1)]], 'businessStatus'],
            'a description longer than the limit' => [['description' => str_repeat('d', FhirTaskWriteRules::MAX_TEXT + 1)], 'description'],
        ];
    }

    /**
     * statusReason and businessStatus fill varchar(255) columns, and description a TEXT one; with
     * sql_mode '' a longer value would be cut without an error, so the limits are checked, up to them.
     */
    public function testTaskTextAsLongAsItsColumnIsKept(): void
    {
        $read = FhirTaskWriteRules::read(self::task([
            'statusReason' => ['text' => str_repeat('r', FhirTaskWriteRules::MAX_SYSTEM)],
            'businessStatus' => ['text' => str_repeat('b', FhirTaskWriteRules::MAX_SYSTEM)],
            'description' => str_repeat('d', FhirTaskWriteRules::MAX_TEXT),
        ]));
        $this->assertSame([], $read['errors']);
        $this->assertSame(FhirTaskWriteRules::MAX_SYSTEM, mb_strlen((string)$read['fields']['status_reason']));
        $this->assertSame(FhirTaskWriteRules::MAX_SYSTEM, mb_strlen((string)$read['fields']['business_status']));
        $this->assertSame(FhirTaskWriteRules::MAX_TEXT, mb_strlen((string)$read['fields']['description']));
    }

    public function testValuesAsLongAsTheirColumnsAreKept(): void
    {
        $system = 'https://example.org/' . str_repeat('s', FhirTaskWriteRules::MAX_SYSTEM - 20);
        $code = str_repeat('c', FhirTaskWriteRules::MAX_CODE);
        $text = str_repeat('t', FhirTaskWriteRules::MAX_SYSTEM);
        $read = FhirTaskWriteRules::read(self::task(['output' => [[
            'type' => ['coding' => [['system' => $system, 'code' => $code]], 'text' => $text],
            'valueCodeableConcept' => ['coding' => [['system' => $system, 'code' => $code]], 'text' => str_repeat('a', FhirTaskWriteRules::MAX_TEXT)],
        ]]]));
        $this->assertSame([], $read['errors']);
        $row = $read['outputs'][0];
        $this->assertSame([$system, $code, $text, $system, $code], [$row['type_system'], $row['type_code'], $row['type_text'], $row['value_system'], $row['value_code']]);
        $this->assertSame(FhirTaskWriteRules::MAX_TEXT, mb_strlen((string)$row['value_text']));
        $this->assertSame(FhirTaskWriteRules::MAX_SYSTEM, mb_strlen($system), 'the system used is exactly at the limit');
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('faults')]
    public function testEachFaultIsNamedByItsElement(array $changes, string $element): void
    {
        $errors = FhirTaskWriteRules::read(self::task($changes))['errors'];
        $this->assertSame([$element], array_keys($errors));
    }

    public function testANullIsReadAsTheElementLeftOut(): void
    {
        // The API hands read() the body as FHIRTask serializes it, which leaves nulls out; read
        // directly, a null reads the same way.
        foreach (['priority', 'code', 'description', 'statusReason', 'businessStatus', 'focus', 'owner', 'requester', 'partOf', 'authoredOn', 'input', 'output'] as $element) {
            $leftOut = self::task();
            unset($leftOut[$element]);
            $this->assertSame(FhirTaskWriteRules::read($leftOut), FhirTaskWriteRules::read(self::task([$element => null])), $element);
        }
        foreach (['status', 'intent', 'for'] as $element) {
            $this->assertSame([$element], array_keys(FhirTaskWriteRules::read(self::task([$element => null]))['errors']), "$element is needed");
        }
    }

    public function testBlankTextCountsAsNone(): void
    {
        // What reads back as nothing is kept as nothing, so the next text along is the one kept.
        $read = FhirTaskWriteRules::read(self::task([
            'statusReason' => ['text' => '  ', 'coding' => [['system' => 'http://example.org', 'code' => 'declined', 'display' => 'Patient declined']]],
            'output' => [
                ['type' => ['text' => ' ', 'coding' => [['system' => FhirTaskService::SDC_TEMP_SYSTEM, 'code' => 'questionnaire-response', 'display' => ' ']]], 'valueReference' => ['reference' => 'QuestionnaireResponse/' . self::RESPONSE, 'display' => ' ']],
                ['type' => ['text' => 'Done'], 'valueCodeableConcept' => ['text' => ' ', 'coding' => [['system' => 'http://example.org/activities', 'code' => 'food-delivered']]]],
            ],
        ]));
        $this->assertSame([], $read['errors']);
        $this->assertSame('Patient declined', $read['fields']['status_reason']);
        $this->assertSame(self::row([
            'type_system' => FhirTaskService::SDC_TEMP_SYSTEM,
            'type_code' => 'questionnaire-response',
            'value_element' => 'valueReference',
            'value_type' => 'QuestionnaireResponse',
            'value_uuid' => self::RESPONSE,
        ]), $read['outputs'][0]);
        $this->assertSame(['http://example.org/activities', 'food-delivered', null, null], [$read['outputs'][1]['value_system'], $read['outputs'][1]['value_code'], $read['outputs'][1]['value_display'], $read['outputs'][1]['value_text']]);
    }

    public function testEveryAllowedReferenceTypeIsAccepted(): void
    {
        foreach (['focus' => FhirTaskWriteRules::FOCUS_TYPES, 'owner' => FhirTaskWriteRules::OWNER_TYPES, 'requester' => FhirTaskWriteRules::REQUESTER_TYPES] as $element => $types) {
            foreach ($types as $type) {
                // A Patient owner or requester has to be the task's own patient.
                $uuid = $type === 'Patient' ? self::PATIENT : self::ORG;
                $read = FhirTaskWriteRules::read(self::task([$element => ['reference' => $type . '/' . $uuid]]));
                $this->assertSame([], $read['errors'], "$element $type");
                $this->assertSame($type, $read['fields'][$element . '_type']);
            }
        }
    }

    public function testTheQuestionnaireTaskKeepsItsCodeSystemAndOutput(): void
    {
        $read = FhirTaskWriteRules::read(self::task([
            'status' => 'completed',
            'code' => ['coding' => [['system' => FhirTaskService::SDC_TEMP_SYSTEM, 'code' => 'complete-questionnaire']]],
            'focus' => ['reference' => 'Questionnaire/' . self::REQUEST],
            // The patient's own task, with the uuid in capitals: the same patient.
            'owner' => ['reference' => 'Patient/' . strtoupper(self::PATIENT)],
            'output' => [[
                'type' => ['coding' => [['system' => FhirTaskService::SDC_TEMP_SYSTEM, 'code' => 'questionnaire-response', 'display' => 'Questionnaire Response']], 'text' => 'Completed form'],
                'valueReference' => ['reference' => 'QuestionnaireResponse/' . self::RESPONSE, 'display' => 'PHQ-9, 17 October 2026'],
            ]],
        ]));
        $this->assertSame([], $read['errors']);
        $this->assertSame([FhirTaskService::SDC_TEMP_SYSTEM, 'complete-questionnaire'], [$read['fields']['code_system'], $read['fields']['code']]);
        $this->assertSame([0 => self::row([
            'type_system' => FhirTaskService::SDC_TEMP_SYSTEM,
            'type_code' => 'questionnaire-response',
            'type_display' => 'Questionnaire Response',
            'type_text' => 'Completed form',
            'value_element' => 'valueReference',
            'value_type' => 'QuestionnaireResponse',
            'value_uuid' => self::RESPONSE,
            'value_display' => 'PHQ-9, 17 October 2026',
        ])], $read['outputs'], 'the type coding and the reference keep their displays');
    }

    public function testThePatientTasksInputsAndOutputsAsSdohClinicalCareWritesThem(): void
    {
        $sdohcc = FhirTaskService::SDOHCC_TEMP_SYSTEM;
        $read = FhirTaskWriteRules::read(self::task([
            'code' => ['coding' => [['system' => $sdohcc, 'code' => 'make-contact']]],
            'owner' => ['reference' => 'RelatedPerson/' . self::ORG],
            'input' => [
                ['type' => ['coding' => [['system' => FhirTaskService::SDC_TEMP_SYSTEM, 'code' => 'questionnaire']]], 'valueCanonical' => 'https://example.org/fhir/Questionnaire/phq-9|1.2'],
                ['type' => ['coding' => [['system' => $sdohcc, 'code' => 'questionnaire-pdf']]], 'valueReference' => ['reference' => 'DocumentReference/' . self::RESPONSE]],
                ['type' => ['coding' => [['system' => $sdohcc, 'code' => 'questionnaire-url']]], 'valueUrl' => 'https://example.org/forms/phq-9'],
                ['type' => ['coding' => [['system' => $sdohcc, 'code' => 'questionnaire-category']]], 'valueCodeableConcept' => ['coding' => [['system' => $sdohcc, 'code' => 'risk-questionnaire', 'display' => 'Risk Questionnaire']]]],
                ['type' => ['coding' => [['system' => $sdohcc, 'code' => 'contact-entity']]], 'valueReference' => ['reference' => 'Organization/' . self::ORG, 'display' => 'Community food pantry']],
            ],
            'output' => [
                ['type' => ['coding' => [['system' => $sdohcc, 'code' => 'chosen-contact']]], 'valueMarkdown' => 'The **food pantry**, on Tuesday'],
                ['type' => ['text' => 'Answer'], 'valueString' => 'Yes'],
                ['type' => ['text' => 'What was done'], 'valueCodeableConcept' => ['coding' => [['system' => 'http://example.org/activities', 'code' => 'food-delivered']], 'text' => 'Food delivered']],
            ],
        ]));
        $this->assertSame([], $read['errors']);
        $this->assertSame([$sdohcc, 'make-contact'], [$read['fields']['code_system'], $read['fields']['code']]);
        $this->assertSame('RelatedPerson', $read['fields']['owner_type'], 'a parent can own the task');
        $this->assertSame(
            ['valueCanonical', 'valueReference', 'valueUrl', 'valueCodeableConcept', 'valueReference'],
            array_column($read['inputs'], 'value_element')
        );
        $this->assertSame('https://example.org/fhir/Questionnaire/phq-9|1.2', $read['inputs'][0]['value_text'], 'a canonical with its version');
        $this->assertSame(['DocumentReference', self::RESPONSE], [$read['inputs'][1]['value_type'], $read['inputs'][1]['value_uuid']]);
        $this->assertSame([$sdohcc, 'risk-questionnaire', 'Risk Questionnaire', null], [$read['inputs'][3]['value_system'], $read['inputs'][3]['value_code'], $read['inputs'][3]['value_display'], $read['inputs'][3]['value_text']]);
        $this->assertSame(['Organization', self::ORG, 'Community food pantry'], [$read['inputs'][4]['value_type'], $read['inputs'][4]['value_uuid'], $read['inputs'][4]['value_display']]);
        $this->assertNull($read['inputs'][1]['value_display'], 'a reference without a display has none');
        $this->assertSame(['valueMarkdown', 'The **food pantry**, on Tuesday'], [$read['outputs'][0]['value_element'], $read['outputs'][0]['value_text']]);
        $this->assertSame(['valueString', 'Yes'], [$read['outputs'][1]['value_element'], $read['outputs'][1]['value_text']]);
        $this->assertSame(['http://example.org/activities', 'food-delivered', 'Food delivered'], [$read['outputs'][2]['value_system'], $read['outputs'][2]['value_code'], $read['outputs'][2]['value_text']]);
    }

    public function testEveryCodeItKnowsIsAccepted(): void
    {
        foreach (FhirTaskWriteRules::CODES as $system => $codes) {
            foreach ($codes as $code) {
                $read = FhirTaskWriteRules::read(self::task(['code' => ['coding' => [['system' => $system, 'code' => $code]]]]));
                $this->assertSame([], $read['errors'], "$system $code");
                $this->assertSame([$system, $code], [$read['fields']['code_system'], $read['fields']['code']]);
            }
        }
    }

    public function testOutputsKeepTheirPlaceInTheList(): void
    {
        $response = ['type' => ['text' => 'Response'], 'valueReference' => ['reference' => 'QuestionnaireResponse/' . self::RESPONSE]];
        $read = FhirTaskWriteRules::read(self::task(['output' => [
            ['type' => ['text' => 'Response'], 'valueReference' => ['reference' => 'Goal/' . self::RESPONSE]],
            $response,
        ]]));
        $this->assertSame(['output[0]'], array_keys($read['errors']));
        $this->assertSame([1], array_keys($read['outputs']), 'the good one is still the second');
        $this->assertNull($read['outputs'][1]['type_system'], 'a type given as text alone has no coding');
    }

    public function testEveryInputAndOutputTypeIsAcceptedUpToTheLimit(): void
    {
        $outputs = array_map(
            static fn(string $type): array => ['type' => ['text' => $type], 'valueReference' => ['reference' => $type . '/' . self::RESPONSE]],
            FhirTaskWriteRules::OUTPUT_TYPES
        );
        $read = FhirTaskWriteRules::read(self::task(['output' => $outputs]));
        $this->assertSame([], $read['errors']);
        $this->assertSame(FhirTaskWriteRules::OUTPUT_TYPES, array_column($read['outputs'], 'value_type'));
        $inputs = array_map(
            static fn(string $type): array => ['type' => ['text' => $type], 'valueReference' => ['reference' => $type . '/' . self::RESPONSE]],
            FhirTaskWriteRules::INPUT_TYPES
        );
        $read = FhirTaskWriteRules::read(self::task(['input' => $inputs]));
        $this->assertSame([], $read['errors']);
        $this->assertSame(FhirTaskWriteRules::INPUT_TYPES, array_column($read['inputs'], 'value_type'));

        $many = array_fill(0, FhirTaskWriteRules::MAX_PARAMETERS, $outputs[0]);
        $this->assertSame([], FhirTaskWriteRules::read(self::task(['output' => $many]))['errors']);
        $many[] = $outputs[0];
        $this->assertSame(['output'], array_keys(FhirTaskWriteRules::read(self::task(['output' => $many]))['errors']));
    }

    /**
     * A task_input or task_output row: these columns, the rest null.
     *
     * @param array<string, string> $columns
     * @return array<string, ?string>
     */
    private static function row(array $columns): array
    {
        $all = ['type_system', 'type_code', 'type_display', 'type_text', 'value_element', 'value_type', 'value_uuid', 'value_system', 'value_code', 'value_display', 'value_text'];
        return array_merge(array_fill_keys($all, null), $columns);
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function transitions(): array
    {
        return [
            'requested to accepted' => ['requested', 'accepted', true],
            'in progress to on hold' => ['in-progress', 'on-hold', true],
            'on hold back to in progress' => ['on-hold', 'in-progress', true],
            'completed stays completed' => ['completed', 'completed', true],
            'completed to in progress' => ['completed', 'in-progress', false],
            'cancelled to requested' => ['cancelled', 'requested', false],
            'failed to completed' => ['failed', 'completed', false],
            'rejected to accepted' => ['rejected', 'accepted', false],
            'completed corrected to entered-in-error' => ['completed', 'entered-in-error', true],
            'requested corrected to entered-in-error' => ['requested', 'entered-in-error', true],
            'entered-in-error to requested' => ['entered-in-error', 'requested', false],
        ];
    }

    #[DataProvider('transitions')]
    public function testAFinalStatusCanOnlyBeCorrected(string $from, string $to, bool $allowed): void
    {
        $this->assertSame($allowed, FhirTaskWriteRules::transitionProblem($from, $to) === null);
    }

    public function testIfMatchTakesAWeakOrStrongVersion(): void
    {
        $this->assertSame(3, FhirTaskRestController::ifMatchVersion('W/"3"'));
        $this->assertSame(12, FhirTaskRestController::ifMatchVersion('"12"'));
        $this->assertNull(FhirTaskRestController::ifMatchVersion(null));
        $this->assertNull(FhirTaskRestController::ifMatchVersion('*'));
        $this->assertFalse(FhirTaskRestController::ifMatchVersion('W/3'));
        $this->assertFalse(FhirTaskRestController::ifMatchVersion('"abc"'));
    }

    public function testATasksVersionBecomesItsETag(): void
    {
        $task = FhirTaskRestController::withETag(new JsonResponse(['resourceType' => 'Task', 'id' => self::PARENT, 'meta' => ['versionId' => '4']]));
        $this->assertSame('W/"4"', $task->headers->get('ETag'));
        $outcome = FhirTaskRestController::withETag(new JsonResponse(['resourceType' => 'OperationOutcome'], Response::HTTP_BAD_REQUEST));
        $this->assertFalse($outcome->headers->has('ETag'), 'only a Task has a version to give');
    }
}
