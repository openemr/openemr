<?php

/**
 * Database tests for recording the observations and vital signs a QuestionnaireResponse's
 * Questionnaire asks for.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Questionnaire\Observation;

use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\R4\FHIRDomainResource\FHIRObservation;
use OpenEMR\Services\FHIR\Observation\FhirObservationObservationFormService;
use OpenEMR\Services\FHIR\Observation\FhirObservationVitalsService;
use OpenEMR\Services\ObservationFormIds;
use OpenEMR\Services\ObservationService;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\Questionnaire\Observation\ObservationExtractionRules;
use OpenEMR\Services\Questionnaire\Observation\QuestionnaireObservationExtraction;
use OpenEMR\Services\Questionnaire\QuestionnaireEncounterFiling;
use OpenEMR\Validators\ProcessingResult;
use PHPUnit\Framework\TestCase;

class QuestionnaireObservationExtractionDatabaseTest extends TestCase
{
    private const PUBPID = 'phpunit-questionnaire-observations';
    private const ADDRESS_BOOK_ORGANIZATION = 'phpunit-questionnaire-observations address book';

    private int $pid;
    private QuestionnaireObservationExtraction $extraction;

    /** @var list<int> */
    private array $encounters = [];

    protected function setUp(): void
    {
        $this->removeTestRows();
        $patient = (new PatientService())->insert([
            'DOB' => '1970-02-03',
            'fname' => 'Recorded',
            'lname' => 'Observations',
            'sex' => 'Female',
            'pubpid' => self::PUBPID,
        ]);
        $this->assertTrue($patient->isValid(), 'test patient');
        $ids = $patient->getFirstDataResult();
        $this->assertIsArray($ids);
        $pid = self::id($ids['pid'] ?? null);
        $this->assertNotNull($pid, 'test patient pid');
        $this->pid = $pid;
        $this->extraction = new QuestionnaireObservationExtraction();
    }

    protected function tearDown(): void
    {
        $this->removeTestRows();
    }

    private function removeTestRows(): void
    {
        foreach ($this->encounters as $encounter) {
            QueryUtils::sqlStatementThrowException('DELETE FROM `form_encounter` WHERE `encounter` = ?', [$encounter]);
        }
        $this->encounters = [];
        QueryUtils::sqlStatementThrowException("DELETE FROM `users` WHERE `username` = '' AND `organization` LIKE ?", [self::ADDRESS_BOOK_ORGANIZATION . '%']);
        $pids = QueryUtils::fetchTableColumn('SELECT `pid` FROM `patient_data` WHERE `pubpid` = ?', 'pid', [self::PUBPID]);
        foreach ($pids as $pid) {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `uuid_mapping` WHERE `target_uuid` IN (SELECT `uuid` FROM `form_vitals` WHERE `pid` = ?)',
                [$pid]
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `questionnaire_vitals_recorded` WHERE `form_vitals_id` IN (SELECT `id` FROM `form_vitals` WHERE `pid` = ?)',
                [$pid]
            );
            foreach (['form_observation', 'form_vitals', 'forms', 'form_questionnaire_assessments'] as $table) {
                QueryUtils::sqlStatementThrowException('DELETE FROM `' . $table . '` WHERE `pid` = ?', [$pid]);
            }
            QueryUtils::sqlStatementThrowException('DELETE FROM `questionnaire_response` WHERE `patient_id` = ?', [$pid]);
            QueryUtils::sqlStatementThrowException('DELETE FROM `patient_data` WHERE `pid` = ?', [$pid]);
        }
    }

    public function testACompletedResponseRecordsItsObservationsAndVitalSigns(): void
    {
        $visit = $this->encounter();
        $responseId = $this->response('completed', $visit, ['phq9-total' => 14, 'mood' => 'LA6569-3', 'weight' => 70]);

        $count = QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));

        $this->assertSame(3, $count);
        $rows = $this->observations($responseId);
        $this->assertSame(['44261-6', '44255-8'], array_column($rows, 'ob_code'));
        $this->assertSame(['14', 'LOINC:LA6569-3'], array_column($rows, 'ob_value'));
        $this->assertSame([null, 'Several days'], array_column($rows, 'ob_value_code_description'));
        $this->assertSame(['final', 'final'], array_column($rows, 'ob_status'));
        $this->assertSame(['survey', 'survey'], array_column($rows, 'ob_type'));
        $this->assertSame((string) $visit, $rows[0]['encounter']);
        $this->assertSame([$visit, 0], $this->form('observation', self::id($rows[0]['form_id'])));

        $vitals = QueryUtils::querySingleRow('SELECT `id`, `weight` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', [$responseId]);
        $this->assertIsArray($vitals);
        $this->assertIsNumeric($vitals['weight']);
        $this->assertEqualsWithDelta(154.323584, (float) $vitals['weight'], 0.000001, 'kilograms stored as pounds');
        $this->assertSame([$visit, 0], $this->form('vitals', self::id($vitals['id'])));
    }

    public function testRecordingAgainUpdatesInPlaceAndMarksARemovedAnswerEnteredInError(): void
    {
        $responseId = $this->response('completed', 0, ['phq9-total' => 14, 'mood' => 'LA6569-3', 'weight' => 70]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $before = array_column($this->observations($responseId), 'id', 'ob_code');

        $this->replaceAnswers($responseId, ['phq9-total' => 9]);
        $count = QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));

        $this->assertSame(1, $count);
        $rows = array_column($this->observations($responseId), null, 'ob_code');
        $this->assertCount(2, $rows, 'no rows added');
        $this->assertSame($before['44261-6'], $rows['44261-6']['id'], 'the same row, updated');
        $this->assertSame(['9', 'final', '1'], [$rows['44261-6']['ob_value'], $rows['44261-6']['ob_status'], self::text($rows['44261-6']['activity'])]);
        $this->assertSame(['entered-in-error', '0'], [$rows['44255-8']['ob_status'], self::text($rows['44255-8']['activity'])]);
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        $this->assertSame([0, 1], $this->form('vitals', $vitalsId), 'the vitals form, left empty, is deleted');
    }

    public function testARepeatedVitalSignIsNotRecordedTwiceAndANestedPanelIsRecordedWholeAndTheVitalsReachFhir(): void
    {
        $responseId = $this->response('completed', 0, []);
        $flag = ['url' => ObservationExtractionRules::EXTRACT_URL, 'valueBoolean' => true];
        $loinc = static fn(string $code): array => [['system' => 'http://loinc.org', 'code' => $code]];
        $questionnaire = [
            'resourceType' => 'Questionnaire',
            'extension' => [$flag, [
                'url' => ObservationExtractionRules::CATEGORY_URL,
                'valueCodeableConcept' => ['coding' => [['code' => 'vital-signs']]],
            ]],
            'item' => [
                ['linkId' => 'weighing', 'type' => 'group', 'repeats' => true, 'item' => [
                    ['linkId' => 'weight', 'type' => 'decimal', 'code' => $loinc('29463-7'), 'extension' => [
                        ['url' => ObservationExtractionRules::UNIT_URL, 'valueCoding' => ['code' => 'kg']],
                    ]],
                ]],
                // A panel in a local code system, which has no code type here: not stored, but
                // what is under it still is.
                ['linkId' => 'outer', 'type' => 'group', 'code' => [['system' => 'http://example.org/local-panels', 'code' => 'home']], 'extension' => [$flag], 'item' => [
                    ['linkId' => 'inner', 'type' => 'group', 'code' => $loinc('24331-1'), 'extension' => [$flag], 'item' => [
                        ['linkId' => 'glucose', 'type' => 'integer', 'code' => $loinc('2339-0')],
                    ]],
                ]],
            ],
        ];
        $answers = ['resourceType' => 'QuestionnaireResponse', 'authored' => '2026-11-20T09:30:00Z', 'item' => [
            ['linkId' => 'weighing', 'item' => [['linkId' => 'weight', 'answer' => [['valueDecimal' => 70]]]]],
            ['linkId' => 'weighing', 'item' => [['linkId' => 'weight', 'answer' => [['valueDecimal' => 71]]]]],
            ['linkId' => 'outer', 'item' => [['linkId' => 'inner', 'item' => [['linkId' => 'glucose', 'answer' => [['valueInteger' => 105]]]]]]],
        ]];
        QueryUtils::sqlStatementThrowException(
            'UPDATE `questionnaire_response` SET `questionnaire` = ?, `questionnaire_response` = ? WHERE `id` = ?',
            [json_encode($questionnaire), json_encode($answers), $responseId]
        );

        $count = QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));

        // The second weight can't go in Vitals, and FHIR serves a weight only as a vital sign, so
        // it is not recorded; it stays in the response.
        $this->assertSame(3, $count, 'one vital sign, the inner panel and the glucose');
        $rows = array_column(QueryUtils::fetchRecords(
            'SELECT `id`, `ob_code`, `ob_value`, `ob_unit`, `parent_observation_id` FROM `form_observation` WHERE `questionnaire_response_id` = ?',
            [$responseId]
        ), null, 'ob_code');
        $this->assertSame(['2339-0', '24331-1'], self::sorted(array_keys($rows)));
        $this->assertNull($rows['24331-1']['parent_observation_id'], 'the panel it was under was not stored');
        $this->assertSame(self::text($rows['24331-1']['id']), self::text($rows['2339-0']['parent_observation_id']), 'the inner panel keeps its member');

        $vitals = QueryUtils::querySingleRow('SELECT `uuid`, `weight`, `user`, `authorized` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', [$responseId]);
        $this->assertIsArray($vitals);
        $this->assertEqualsWithDelta(154.323584, (float) self::text($vitals['weight']), 0.000001, 'the first weight is in Vitals');
        $this->assertSame(['', '0'], [self::text($vitals['user']), self::text($vitals['authorized'])], 'a patient answered: no one is named, not the reviewer');
        $mapped = QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS `mapped` FROM `uuid_mapping` WHERE `target_uuid` = ? AND `resource` = 'Observation' AND `resource_path` = ?",
            'mapped',
            [$vitals['uuid'], 'category=vital-signs&code=29463-7']
        );
        $this->assertSame('1', self::text($mapped), 'FHIR can list the weight');
    }

    public function testAResponseWithNothingThatCanBeStoredGetsNoForm(): void
    {
        $responseId = $this->response('completed', 0, []);
        $questionnaire = [
            'resourceType' => 'Questionnaire',
            'extension' => [['url' => ObservationExtractionRules::EXTRACT_URL, 'valueBoolean' => true]],
            'item' => [
                // A local code system has no code type here, so the answer can't be stored.
                ['linkId' => 'safety', 'type' => 'integer', 'code' => [['system' => 'http://example.org/local-scores', 'code' => 'safety']]],
            ],
        ];
        $answers = ['resourceType' => 'QuestionnaireResponse', 'authored' => '2026-11-20T09:30:00Z', 'item' => [
            ['linkId' => 'safety', 'answer' => [['valueInteger' => 3]]],
        ]];
        QueryUtils::sqlStatementThrowException(
            'UPDATE `questionnaire_response` SET `questionnaire` = ?, `questionnaire_response` = ? WHERE `id` = ?',
            [json_encode($questionnaire), json_encode($answers), $responseId]
        );

        $this->assertSame(0, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));

        $this->assertSame([], $this->observations($responseId));
        $forms = QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS `forms` FROM `forms` WHERE `pid` = ? AND `formdir` = 'observation'",
            'forms',
            [$this->pid]
        );
        $this->assertSame('0', self::text($forms), 'no Observations form, not even a deleted one');
    }

    public function testAResponseNotCompletedRecordsNothing(): void
    {
        $responseId = $this->response('in-progress', 0, ['phq9-total' => 14]);

        $this->assertSame(0, $this->extraction->record($responseId, $this->pid, 'admin'));
        $this->assertSame([], $this->observations($responseId));
    }

    public function testAReopenedResponseTakesBackWhatItRecordedUntilItIsCompletedAgain(): void
    {
        $responseId = $this->response('completed', 0, ['phq9-total' => 14, 'weight' => 70]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $rows = $this->observations($responseId);
        $formId = self::id($rows[0]['form_id']);
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));

        $this->setStatus($responseId, 'in-progress');
        $this->assertSame(0, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));
        $this->assertSame(['entered-in-error', '0'], [self::text($this->observations($responseId)[0]['ob_status']), self::text($this->observations($responseId)[0]['activity'])]);
        $this->assertSame([0, 1], $this->form('observation', $formId));
        $this->assertSame([0, 1], $this->form('vitals', $vitalsId));

        $this->setStatus($responseId, 'completed');
        $this->assertSame(2, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));
        $this->assertSame(['final', '1'], [self::text($this->observations($responseId)[0]['ob_status']), self::text($this->observations($responseId)[0]['activity'])]);
        $this->assertSame([0, 0], $this->form('observation', $formId));
        $this->assertSame([0, 0], $this->form('vitals', $vitalsId));
    }

    public function testFormsAClinicianDeletedStayDeletedWhenRecordingAgain(): void
    {
        $responseId = $this->response('completed', 0, ['phq9-total' => 14, 'weight' => 70]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $formId = self::id($this->observations($responseId)[0]['form_id']);
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        QueryUtils::sqlStatementThrowException(
            "UPDATE `forms` SET `deleted` = 1 WHERE `pid` = ? AND ((`formdir` = 'observation' AND `form_id` = ?) OR (`formdir` = 'vitals' AND `form_id` = ?))",
            [$this->pid, $formId, $vitalsId]
        );

        $this->replaceAnswers($responseId, ['phq9-total' => 9, 'weight' => 80]);
        foreach ([1, 2] as $recording) {
            $count = QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));

            $this->assertSame(0, $count, 'recording ' . $recording);
            $row = $this->observations($responseId)[0];
            $this->assertSame(['14', 'final', '0'], [self::text($row['ob_value']), self::text($row['ob_status']), self::text($row['activity'])], 'made inactive, not rewritten');
            $this->assertSame([0, 1], $this->form('observation', $formId), 'recording ' . $recording);
            $this->assertSame([0, 1], $this->form('vitals', $vitalsId), 'recording ' . $recording);
            $weight = QueryUtils::fetchSingleValue('SELECT `weight` FROM `form_vitals` WHERE `id` = ?', 'weight', [$vitalsId]);
            $this->assertIsNumeric($weight);
            $this->assertEqualsWithDelta(154.323584, (float) $weight, 0.000001, 'the vitals are left as they were');
        }
    }

    public function testAFailureUndoesWhatWasRecorded(): void
    {
        $responseId = $this->response('completed', 0, ['phq9-total' => 14, 'weight' => 70]);

        $failure = null;
        try {
            QueryUtils::inTransaction(function () use ($responseId): void {
                $this->extraction->record($responseId, $this->pid, 'admin');
                throw new \RuntimeException('the approval fails after recording');
            });
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }

        $this->assertSame('the approval fails after recording', $failure);

        $this->assertSame([], $this->observations($responseId));
        $this->assertNull(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
    }

    /**
     * A patient's answers are recorded naming no user. Address book entries have no username
     * either, so the Observation form must not match them, or it would list each observation
     * once per entry.
     */
    public function testAnObservationFromAPatientsAnswersIsListedOnce(): void
    {
        foreach ([1, 2] as $entry) {
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO `users` (`username`, `organization`, `abook_type`) VALUES ('', ?, 'external_org')",
                [self::ADDRESS_BOOK_ORGANIZATION . ' ' . $entry]
            );
        }
        $responseId = $this->response('completed', 0, ['phq9-total' => 14, 'mood' => 'LA6569-3']);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $rows = $this->observations($responseId);
        $this->assertSame(['', ''], array_map(self::text(...), array_column($rows, 'user')), 'a patient answered: no one is named');

        $listed = (new ObservationService())->search(['form_id' => self::text($rows[0]['form_id']), 'pid' => (string) $this->pid])->getData();

        $this->assertIsArray($listed);
        $this->assertSame(
            self::sorted(array_map(self::text(...), array_column($rows, 'id'))),
            self::sorted(array_map(self::text(...), array_column($listed, 'id')))
        );
    }

    /**
     * Recording one response leaves no lock that keeps another session from starting the first
     * recording of a different response. A locking read of the response's existing vitals took a
     * gap lock that blocked the other session's insert; two such sessions deadlocked.
     */
    public function testRecordingAResponseLeavesAnotherResponsesFirstRecordingFree(): void
    {
        $first = $this->response('completed', 0, ['weight' => 70]);
        $second = $this->response('completed', 0, ['weight' => 71]);
        $other = self::secondConnection();

        $blocked = QueryUtils::inTransaction(function () use ($first, $second, $other): ?string {
            $this->extraction->record($first, $this->pid, 'admin');
            // While this recording is still open, another session inserts the second response's
            // vitals, as its first recording would.
            // @phpstan-ignore openemr.transactionControl (a second session, holding its insert open)
            $other->begin_transaction();
            try {
                $inserted = $other->execute_query(
                    'INSERT INTO `form_vitals` (`date`, `pid`, `questionnaire_response_id`) VALUES (NOW(), ?, ?)',
                    [$this->pid, $second]
                );
                return $inserted === false ? $other->error : null;
            } catch (\mysqli_sql_exception $e) {
                // mysqli's report mode is process-wide and left as OpenEMR set it, so a failure
                // may come back either way.
                return $e->getMessage();
            } finally {
                // @phpstan-ignore openemr.transactionControl (ending the second session's transaction)
                $other->rollback();
                $other->close();
            }
        });

        $this->assertNull($blocked, 'the other session was not kept waiting');
        $this->assertNotNull(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$first]));
    }

    public function testFilingTheFormMovesWhatWasRecordedIntoTheEncounter(): void
    {
        $visit = $this->encounter();
        $responseId = $this->response('completed', 0, ['phq9-total' => 14, 'weight' => 70]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $formId = QueryUtils::sqlInsert(
            "INSERT INTO `form_questionnaire_assessments` (`response_id`, `pid`, `form_name`) VALUES (?, ?, 'PHPUnit observations')",
            [self::responseUuid($responseId), $this->pid]
        );
        QueryUtils::sqlInsert(
            "INSERT INTO `forms` (`date`, `encounter`, `form_name`, `form_id`, `pid`, `user`, `formdir`, `deleted`)"
            . " VALUES (NOW(), 0, 'PHPUnit observations', ?, ?, 'admin', 'questionnaire_assessments', 0)",
            [$formId, $this->pid]
        );

        (new QuestionnaireEncounterFiling())->fileForm($formId, $this->pid, $visit);

        $rows = $this->observations($responseId);
        $this->assertSame([(string) $visit], array_column($rows, 'encounter'));
        $this->assertSame($visit, $this->form('observation', self::id($rows[0]['form_id']))[0]);
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        $this->assertSame($visit, $this->form('vitals', $vitalsId)[0]);
    }

    /**
     * Staff can link an observation to a response by hand on the Observation form. Recording and
     * filing the response leave that row, and its form, where they are.
     */
    public function testAnObservationLinkedToTheResponseByHandIsLeftAlone(): void
    {
        $visit = $this->encounter();
        $responseId = $this->response('completed', 0, ['phq9-total' => 14]);
        $handFormId = (new ObservationFormIds())->next();
        $handId = QueryUtils::sqlInsert(
            'INSERT INTO `form_observation` (`uuid`, `form_id`, `pid`, `encounter`, `user`, `groupname`, `authorized`, `activity`, `date`,'
            . ' `code`, `ob_code`, `code_type`, `description`, `ob_type`, `ob_status`, `questionnaire_response_id`)'
            . " VALUES (?, ?, ?, ?, 'admin', 'Default', 1, 1, NOW(), 'LOINC:72133-2', '72133-2', 'LOINC', 'Linked by hand', 'survey', 'final', ?)",
            [(new UuidRegistry(['table_name' => 'form_observation']))->createUuid(), $handFormId, $this->pid, $visit, $responseId]
        );
        QueryUtils::sqlInsert(
            "INSERT INTO `forms` (`date`, `encounter`, `form_name`, `form_id`, `pid`, `user`, `formdir`, `deleted`)"
            . " VALUES (NOW(), ?, 'Observation', ?, ?, 'admin', 'observation', 0)",
            [$visit, $handFormId, $this->pid]
        );

        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $filedIn = $this->encounter();
        $this->extraction->moveToEncounter(self::responseUuid($responseId), $this->pid, $filedIn);

        $hand = QueryUtils::querySingleRow('SELECT `form_id`, `encounter`, `ob_status`, `activity` FROM `form_observation` WHERE `id` = ?', [$handId]);
        $this->assertIsArray($hand);
        $this->assertSame(
            [(string) $handFormId, (string) $visit, 'final', '1'],
            [self::text($hand['form_id']), self::text($hand['encounter']), self::text($hand['ob_status']), self::text($hand['activity'])],
            'the hand-linked row is not voided, taken over or moved'
        );
        $this->assertSame([$visit, 0], $this->form('observation', $handFormId), 'nor is its form');
        $recorded = array_values(array_filter($this->observations($responseId), fn(array $row): bool => self::id($row['id']) !== $handId));
        $this->assertCount(1, $recorded);
        $this->assertNotSame((string) $handFormId, self::text($recorded[0]['form_id']), 'the recording has a form of its own');
        $this->assertSame((string) $filedIn, self::text($recorded[0]['encounter']));
    }

    public function testDeletingTheQuestionnaireTakesBackWhatItRecorded(): void
    {
        $visit = $this->encounter();
        $responseId = $this->response('completed', $visit, ['phq9-total' => 14, 'weight' => 70]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $formId = QueryUtils::sqlInsert(
            "INSERT INTO `form_questionnaire_assessments` (`response_id`, `pid`, `form_name`) VALUES (?, ?, 'PHPUnit observations')",
            [self::responseUuid($responseId), $this->pid]
        );
        $formsId = QueryUtils::sqlInsert(
            "INSERT INTO `forms` (`date`, `encounter`, `form_name`, `form_id`, `pid`, `user`, `formdir`, `deleted`)"
            . " VALUES (NOW(), ?, 'PHPUnit observations', ?, ?, 'admin', 'questionnaire_assessments', 0)",
            [$visit, $formId, $this->pid]
        );

        $puuid = QueryUtils::fetchSingleValue('SELECT `uuid` FROM `patient_data` WHERE `pid` = ?', 'uuid', [$this->pid]);
        $this->assertIsString($puuid);
        // Only the weight this response recorded: a new patient can reuse the pid of one another
        // test deleted, and calculated averages it left for that pid would be served as well.
        $weight = fn(): ProcessingResult => (new FhirObservationVitalsService())->getAll(['code' => 'http://loinc.org|29463-7'], UuidRegistry::uuidToString($puuid));
        $before = $weight()->getData();
        $this->assertIsArray($before);
        $this->assertCount(1, $before, 'FHIR serves the recorded weight');

        $this->assertTrue($this->extraction->deleteQuestionnaireForm($formsId, 'admin'));

        $this->assertSame([$visit, 1], $this->form('questionnaire_assessments', $formId), 'the questionnaire form is deleted');
        $rows = $this->observations($responseId);
        $this->assertSame([['entered-in-error', '0']], array_map(fn(array $row): array => [self::text($row['ob_status']), self::text($row['activity'])], $rows));
        $this->assertSame([$visit, 1], $this->form('observation', self::id($rows[0]['form_id'])), 'the Observations form is deleted');
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        $this->assertSame([$visit, 1], $this->form('vitals', $vitalsId), 'the Vitals form is deleted');
        $served = $weight();
        $this->assertTrue($served->isValid());
        $this->assertSame([], $served->getData(), 'FHIR no longer serves the deleted vital signs');
    }

    /**
     * A save commits its answers before it records them. A delete of its questionnaire form in
     * between found nothing to take back, so the recording that follows takes back instead of
     * recording.
     */
    public function testDeletingAFormThatIsNotAQuestionnaireIsLeftToTheOrdinaryDelete(): void
    {
        $responseId = $this->response('completed', 0, ['weight' => 70]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $vitalsFormsId = self::id(QueryUtils::fetchSingleValue(
            "SELECT f.`id` FROM `forms` AS f JOIN `form_vitals` AS v ON v.`id` = f.`form_id` WHERE f.`formdir` = 'vitals' AND v.`questionnaire_response_id` = ?",
            'id',
            [$responseId]
        ));
        $this->assertNotNull($vitalsFormsId);

        $this->assertFalse($this->extraction->deleteQuestionnaireForm($vitalsFormsId, 'admin'));
        $this->assertSame('0', self::text(QueryUtils::fetchSingleValue('SELECT `deleted` FROM `forms` WHERE `id` = ?', 'deleted', [$vitalsFormsId])));
    }

    public function testRecordingAfterTheQuestionnaireWasDeletedRecordsNothing(): void
    {
        $visit = $this->encounter();
        $responseId = $this->response('completed', $visit, ['phq9-total' => 14, 'weight' => 70]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $formId = QueryUtils::sqlInsert(
            "INSERT INTO `form_questionnaire_assessments` (`response_id`, `pid`, `form_name`) VALUES (?, ?, 'PHPUnit observations')",
            [self::responseUuid($responseId), $this->pid]
        );
        QueryUtils::sqlInsert(
            "INSERT INTO `forms` (`date`, `encounter`, `form_name`, `form_id`, `pid`, `user`, `formdir`, `deleted`)"
            . " VALUES (NOW(), ?, 'PHPUnit observations', ?, ?, 'admin', 'questionnaire_assessments', 1)",
            [$visit, $formId, $this->pid]
        );

        $count = QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));

        $this->assertSame(0, $count);
        $rows = $this->observations($responseId);
        $this->assertSame([['entered-in-error', '0']], array_map(fn(array $row): array => [self::text($row['ob_status']), self::text($row['activity'])], $rows));
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        $this->assertSame([$visit, 1], $this->form('vitals', $vitalsId));
    }

    /**
     * A questionnaire turned off in Questionnaire Availability starts no new recordings, and a
     * response that already recorded keeps its recording up to date, so no value goes stale and
     * none is withdrawn; turned on again, a response records when next saved. A response not
     * linked by id is matched by its questionnaire id.
     */
    public function testAQuestionnaireTurnedOffStartsNoRecordingAndKeepsExistingOnesUpToDate(): void
    {
        $repositoryId = QueryUtils::sqlInsert(
            "INSERT INTO `questionnaire_repository` (`name`, `questionnaire_id`, `type`, `active`, `record_observations`) VALUES ('PHPUnit observations off', 'phpunit-observations-off', 'Questionnaire', 1, 1)"
        );
        try {
            $visit = $this->encounter();
            $responseId = $this->response('completed', $visit, ['phq9-total' => 14]);
            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_response` SET `questionnaire_foreign_id` = ? WHERE `id` = ?', [$repositoryId, $responseId]);
            $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));
            $off = $this->response('completed', $visit, ['phq9-total' => 5]);
            QueryUtils::sqlStatementThrowException("UPDATE `questionnaire_response` SET `questionnaire_id` = 'phpunit-observations-off' WHERE `id` = ?", [$off]);

            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_repository` SET `record_observations` = 0 WHERE `id` = ?', [$repositoryId]);
            $this->replaceAnswers($responseId, ['phq9-total' => 9]);

            $this->assertSame(0, QueryUtils::inTransaction(fn(): int => $this->extraction->record($off, $this->pid, 'admin')));
            $this->assertSame([], $this->observations($off), 'nothing recorded while it is off');
            $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));
            $kept = $this->observations($responseId);
            $this->assertSame([['9', 'final', '1']], array_map(fn(array $row): array => [self::text($row['ob_value']), self::text($row['ob_status']), self::text($row['activity'])], $kept), 'saved again while off, what it recorded is updated, not withdrawn');

            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_repository` SET `record_observations` = 1 WHERE `id` = ?', [$repositoryId]);
            $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($off, $this->pid, 'admin')));
            $this->assertSame(['5'], array_map(fn(array $row): string => self::text($row['ob_value']), $this->observations($off)), 'on again, it records when next saved');
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM `questionnaire_repository` WHERE `id` = ?', [$repositoryId]);
        }
    }

    /**
     * A response whose recording a reopen took back has nothing left in the chart, so once its
     * questionnaire is turned off, completing it again records nothing: the rows the reopen
     * marked entered in error do not count as a recording to keep up to date.
     */
    public function testAReopenedResponseOfATurnedOffQuestionnaireDoesNotRecordAgain(): void
    {
        $repositoryId = QueryUtils::sqlInsert(
            "INSERT INTO `questionnaire_repository` (`name`, `questionnaire_id`, `type`, `active`, `record_observations`) VALUES ('PHPUnit observations reopened', 'phpunit-observations-reopened', 'Questionnaire', 1, 1)"
        );
        try {
            $responseId = $this->response('completed', 0, ['phq9-total' => 14, 'weight' => 70]);
            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_response` SET `questionnaire_foreign_id` = ? WHERE `id` = ?', [$repositoryId, $responseId]);
            $this->assertSame(2, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));
            $this->setStatus($responseId, 'in-progress');
            QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));

            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_repository` SET `record_observations` = 0 WHERE `id` = ?', [$repositoryId]);
            $this->setStatus($responseId, 'completed');
            $this->replaceAnswers($responseId, ['phq9-total' => 9, 'weight' => 72]);

            $this->assertSame(0, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));
            $this->assertSame(
                [['14', 'entered-in-error', '0']],
                array_map(fn(array $row): array => [self::text($row['ob_value']), self::text($row['ob_status']), self::text($row['activity'])], $this->observations($responseId)),
                'what the reopen took back stays taken back, and nothing new is recorded'
            );
            $this->assertSame('0', self::text(QueryUtils::fetchSingleValue('SELECT `activity` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'activity', [$responseId])));
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM `questionnaire_repository` WHERE `id` = ?', [$repositoryId]);
        }
    }

    /**
     * A response matched by questionnaire id reads the active repository rows with it, the
     * ones the availability grid shows, not an older inactive import. A response linked to
     * a repository row since deleted falls back to the same match instead of recording. One
     * matching only inactive rows records.
     */
    public function testTheQuestionnaireIdMatchReadsTheActiveRowsAndAStaleLinkFallsBackToThem(): void
    {
        $old = QueryUtils::sqlInsert(
            "INSERT INTO `questionnaire_repository` (`name`, `questionnaire_id`, `type`, `active`, `record_observations`) VALUES ('PHPUnit observations old import', 'phpunit-observations-twice', 'Questionnaire', 0, 1)"
        );
        $current = QueryUtils::sqlInsert(
            "INSERT INTO `questionnaire_repository` (`name`, `questionnaire_id`, `type`, `active`, `record_observations`) VALUES ('PHPUnit observations current import', 'phpunit-observations-twice', 'Questionnaire', 1, 0)"
        );
        try {
            $unlinked = $this->response('completed', 0, ['phq9-total' => 14]);
            $stale = $this->response('completed', 0, ['phq9-total' => 5]);
            QueryUtils::sqlStatementThrowException(
                "UPDATE `questionnaire_response` SET `questionnaire_id` = 'phpunit-observations-twice' WHERE `id` IN (?, ?)",
                [$unlinked, $stale]
            );
            $gone = (self::id(QueryUtils::fetchSingleValue('SELECT MAX(`id`) AS `id` FROM `questionnaire_repository`', 'id')) ?? 0) + 1000;
            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_response` SET `questionnaire_foreign_id` = ? WHERE `id` = ?', [$gone, $stale]);

            $this->assertSame(0, QueryUtils::inTransaction(fn(): int => $this->extraction->record($unlinked, $this->pid, 'admin')), 'the current import is off');
            $this->assertSame(0, QueryUtils::inTransaction(fn(): int => $this->extraction->record($stale, $this->pid, 'admin')), 'a stale link reads the current import too');
            $this->assertSame([], $this->observations($unlinked));
            $this->assertSame([], $this->observations($stale));

            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_repository` SET `record_observations` = 1 WHERE `id` = ?', [$current]);
            $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($stale, $this->pid, 'admin')), 'turned on, it records');

            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_repository` SET `record_observations` = 0, `active` = 0 WHERE `id` = ?', [$current]);
            $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($unlinked, $this->pid, 'admin')), 'matching only inactive rows, it records');
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM `questionnaire_repository` WHERE `id` IN (?, ?)', [$old, $current]);
        }
    }

    /**
     * Matched by questionnaire id, a response records only if every active copy allows it:
     * the grid shows a box for each, and unticking any one turns recording off.
     */
    public function testAQuestionnaireIdMatchRecordsOnlyIfEveryActiveCopyAllowsIt(): void
    {
        $older = QueryUtils::sqlInsert(
            "INSERT INTO `questionnaire_repository` (`name`, `questionnaire_id`, `type`, `active`, `record_observations`) VALUES ('PHPUnit observations copy one', 'phpunit-observations-copies', 'Questionnaire', 1, 0)"
        );
        $newer = QueryUtils::sqlInsert(
            "INSERT INTO `questionnaire_repository` (`name`, `questionnaire_id`, `type`, `active`, `record_observations`) VALUES ('PHPUnit observations copy two', 'phpunit-observations-copies', 'Questionnaire', 1, 1)"
        );
        try {
            $responseId = $this->response('completed', 0, ['phq9-total' => 14]);
            QueryUtils::sqlStatementThrowException(
                "UPDATE `questionnaire_response` SET `questionnaire_id` = 'phpunit-observations-copies' WHERE `id` = ?",
                [$responseId]
            );

            $this->assertSame(0, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), 'the older copy is off');
            $this->assertSame([], $this->observations($responseId));

            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_repository` SET `record_observations` = 1 WHERE `id` = ?', [$older]);
            $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), 'every copy is on');
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM `questionnaire_repository` WHERE `id` IN (?, ?)', [$older, $newer]);
        }
    }

    /**
     * Turned off, a response with a live recording keeps that recording up to date but adds
     * nothing to the chart: an item answered for the first time records no observation, and
     * vitals answered for the first time get no Vitals form.
     */
    public function testATurnedOffQuestionnaireUpdatesWhatIsLiveButAddsNothing(): void
    {
        $repositoryId = QueryUtils::sqlInsert(
            "INSERT INTO `questionnaire_repository` (`name`, `questionnaire_id`, `type`, `active`, `record_observations`) VALUES ('PHPUnit observations update only', 'phpunit-observations-update-only', 'Questionnaire', 1, 1)"
        );
        try {
            $weighed = $this->response('completed', 0, ['weight' => 70]);
            $scored = $this->response('completed', 0, ['phq9-total' => 14]);
            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_response` SET `questionnaire_foreign_id` = ? WHERE `id` IN (?, ?)', [$repositoryId, $weighed, $scored]);
            $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($weighed, $this->pid, 'admin')));
            $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($scored, $this->pid, 'admin')));
            $vitals = fn(int $responseId): array => QueryUtils::fetchRecords('SELECT `weight`, `height`, `activity` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', [$responseId]);
            $weightBefore = self::text($vitals($weighed)[0]['weight'] ?? null);

            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_repository` SET `record_observations` = 0 WHERE `id` = ?', [$repositoryId]);
            $this->replaceAnswers($weighed, ['weight' => 80, 'height' => 180, 'phq9-total' => 9]);
            $this->replaceAnswers($scored, ['phq9-total' => 5, 'weight' => 72]);
            QueryUtils::inTransaction(fn(): int => $this->extraction->record($weighed, $this->pid, 'admin'));
            QueryUtils::inTransaction(fn(): int => $this->extraction->record($scored, $this->pid, 'admin'));

            $this->assertSame([], $this->observations($weighed), 'a PHQ-9 total answered for the first time is not recorded');
            $weighedVitals = $vitals($weighed);
            $this->assertCount(1, $weighedVitals);
            $this->assertSame('1', self::text($weighedVitals[0]['activity']));
            $this->assertNotSame($weightBefore, self::text($weighedVitals[0]['weight']), 'the live weight is kept up to date');
            $this->assertSame(0.0, (float) self::text($weighedVitals[0]['height']), 'a height answered for the first time is not added to the live Vitals row');
            $this->assertSame(
                [['5', 'final', '1']],
                array_map(fn(array $row): array => [self::text($row['ob_value']), self::text($row['ob_status']), self::text($row['activity'])], $this->observations($scored)),
                'the live PHQ-9 total is kept up to date'
            );
            $this->assertSame([], $vitals($scored), 'a weight answered for the first time gets no Vitals form');
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM `questionnaire_repository` WHERE `id` = ?', [$repositoryId]);
        }
    }

    /**
     * Recording again changes only the vital signs the response wrote, and only while they still
     * hold what it wrote: a weight a clinician corrected and a pulse they added are kept, and the
     * height the response still owns is updated.
     */
    public function testRecordingAgainKeepsAVitalSignAClinicianCorrectedOrAdded(): void
    {
        $responseId = $this->response('completed', 0, ['weight' => 70, 'height' => 180]);
        $this->assertSame(2, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        QueryUtils::sqlStatementThrowException(
            "UPDATE `form_vitals` SET `weight` = 160, `pulse` = 88, `date` = '2026-11-21 14:00:00', `user` = 'clinician', `authorized` = 1 WHERE `id` = ?",
            [$vitalsId]
        );

        $this->replaceAnswers($responseId, ['weight' => 75, 'height' => 182]);
        $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), 'only the height is still the response\'s');

        $vitals = QueryUtils::querySingleRow('SELECT `weight`, `height`, `pulse`, `activity`, `date`, `user` FROM `form_vitals` WHERE `id` = ?', [$vitalsId]);
        $this->assertIsArray($vitals);
        $this->assertSame(['2026-11-21 14:00:00', 'clinician'], [self::text($vitals['date']), self::text($vitals['user'])], "the form keeps the clinician's date and author");
        $this->assertEqualsWithDelta(160.0, (float) self::text($vitals['weight']), 0.000001, 'the corrected weight is kept');
        $this->assertEqualsWithDelta(88.0, (float) self::text($vitals['pulse']), 0.000001, 'the added pulse is kept');
        $this->assertEqualsWithDelta(71.653543, (float) self::text($vitals['height']), 0.0001, 'the height is updated to 182 cm, in inches');
        $this->assertSame('1', self::text($vitals['activity']));

        // Cleared after the correction, the weight is still the clinician's.
        QueryUtils::sqlStatementThrowException('UPDATE `form_vitals` SET `weight` = 0 WHERE `id` = ?', [$vitalsId]);
        $this->replaceAnswers($responseId, ['weight' => 75, 'height' => 184]);
        $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));
        $weight = QueryUtils::fetchSingleValue('SELECT `weight` FROM `form_vitals` WHERE `id` = ?', 'weight', [$vitalsId]);
        $this->assertEqualsWithDelta(0.0, (float) self::text($weight), 0.000001, 'the weight corrected and then cleared stays cleared');
    }

    /**
     * Taking back a Vitals form that holds a clinician's reading clears only what the response
     * wrote, and leaves the form; completing the response again fills the cleared column.
     */
    public function testATakeBackLeavesAVitalsFormThatHoldsAClinicianReading(): void
    {
        $responseId = $this->response('completed', 0, ['weight' => 70]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        QueryUtils::sqlStatementThrowException('UPDATE `form_vitals` SET `pulse` = 88 WHERE `id` = ?', [$vitalsId]);
        $vitals = fn(): array => QueryUtils::querySingleRow('SELECT `weight`, `pulse`, `activity` FROM `form_vitals` WHERE `id` = ?', [$vitalsId]) ?: [];

        $this->setStatus($responseId, 'in-progress');
        $this->assertSame(0, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));
        $this->assertSame([0, 0], $this->form('vitals', $vitalsId), 'the form stays, with the clinician\'s pulse');
        $this->assertEqualsWithDelta(0.0, (float) self::text($vitals()['weight'] ?? null), 0.000001, 'the weight is cleared');
        $this->assertEqualsWithDelta(88.0, (float) self::text($vitals()['pulse'] ?? null), 0.000001, 'the pulse is kept');
        $this->assertSame('1', self::text($vitals()['activity'] ?? null));

        $this->setStatus($responseId, 'completed');
        $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));
        $this->assertEqualsWithDelta(154.323584, (float) self::text($vitals()['weight'] ?? null), 0.000001);
        $this->assertEqualsWithDelta(88.0, (float) self::text($vitals()['pulse'] ?? null), 0.000001);
    }

    /**
     * A reading a clinician cleared stays cleared, through as many recordings as follow, even
     * while the response still owns another reading in the form.
     */
    public function testAVitalSignAClinicianClearedIsNotFilledAgain(): void
    {
        $responseId = $this->response('completed', 0, ['weight' => 70, 'height' => 180]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        QueryUtils::sqlStatementThrowException('UPDATE `form_vitals` SET `weight` = 0 WHERE `id` = ?', [$vitalsId]);

        foreach ([182, 184] as $height) {
            $this->replaceAnswers($responseId, ['weight' => 75, 'height' => $height]);
            $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), "only the height is the response's");
            $weight = QueryUtils::fetchSingleValue('SELECT `weight` FROM `form_vitals` WHERE `id` = ?', 'weight', [$vitalsId]);
            $this->assertEqualsWithDelta(0.0, (float) self::text($weight), 0.000001, "the cleared weight stays cleared after recording a height of $height cm");
        }
    }

    /**
     * Once a clinician edits a reading, it stays theirs: setting it back to the value the
     * response wrote doesn't hand it back.
     */
    public function testAVitalSignSetBackToTheResponsesValueStaysTheClinicians(): void
    {
        $responseId = $this->response('completed', 0, ['weight' => 70, 'height' => 180]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        $written = self::text(QueryUtils::fetchSingleValue('SELECT `weight` FROM `form_vitals` WHERE `id` = ?', 'weight', [$vitalsId]));
        QueryUtils::sqlStatementThrowException('UPDATE `form_vitals` SET `weight` = 160 WHERE `id` = ?', [$vitalsId]);
        $this->replaceAnswers($responseId, ['weight' => 70, 'height' => 182]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));

        QueryUtils::sqlStatementThrowException('UPDATE `form_vitals` SET `weight` = ? WHERE `id` = ?', [$written, $vitalsId]);
        $this->replaceAnswers($responseId, ['weight' => 75, 'height' => 184]);
        $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), 'only the height is the response\'s');
        $weight = QueryUtils::fetchSingleValue('SELECT `weight` FROM `form_vitals` WHERE `id` = ?', 'weight', [$vitalsId]);
        $this->assertEqualsWithDelta((float) $written, (float) self::text($weight), 0.000001, 'the weight the clinician set is kept, not replaced with 75 kg');
    }

    /**
     * A clinician who saves the Vitals form without changing anything doesn't take it over,
     * though the save rounds the readings and recomputes the BMI: the response's form already
     * holds that BMI. Recording again updates the readings and the BMI with them, and a
     * take-back still removes the form.
     */
    public function testAVitalsFormSavedUnchangedStaysTheResponses(): void
    {
        $responseId = $this->response('completed', 0, ['weight' => 70, 'height' => 180]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        $this->assertEqualsWithDelta(21.60, $this->vitalsBmi($vitalsId), 0.01, 'the form holds the BMI of 70 kg and 180 cm');
        $this->saveVitalsFormUnchanged($vitalsId);

        $this->replaceAnswers($responseId, ['weight' => 75, 'height' => 182]);
        $this->assertSame(2, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), 'both readings are still the response\'s');
        $this->assertEqualsWithDelta(22.64, $this->vitalsBmi($vitalsId), 0.01, 'the BMI follows them');
        $this->assertSame(
            'Normal',
            self::text(QueryUtils::fetchSingleValue('SELECT `BMI_status` FROM `form_vitals` WHERE `id` = ?', 'BMI_status', [$vitalsId])),
            'with its category, as the Vitals form sets it'
        );

        $this->setStatus($responseId, 'in-progress');
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $this->assertSame([0, 1], $this->form('vitals', $vitalsId), 'the form is taken back');
    }

    /**
     * A weight a clinician corrects in the Vitals form takes the BMI the form recomputes with
     * it: both are theirs, and the height the response still owns is updated.
     */
    public function testAWeightCorrectedInTheVitalsFormTakesItsBmiWithIt(): void
    {
        $responseId = $this->response('completed', 0, ['weight' => 70, 'height' => 180]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        $this->saveVitalsFormUnchanged($vitalsId, ['weight' => '160']);
        $theirs = $this->vitalsBmi($vitalsId);

        $this->replaceAnswers($responseId, ['weight' => 75, 'height' => 184]);
        $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), 'only the height is the response\'s');
        $vitals = QueryUtils::querySingleRow('SELECT `weight`, `height` FROM `form_vitals` WHERE `id` = ?', [$vitalsId]);
        $this->assertIsArray($vitals);
        $this->assertEqualsWithDelta(160.0, (float) self::text($vitals['weight']), 0.000001, 'the corrected weight is kept');
        $this->assertEqualsWithDelta($theirs, $this->vitalsBmi($vitalsId), 0.000001, 'the BMI the form computed from it is kept');
        $this->assertEqualsWithDelta(72.440945, (float) self::text($vitals['height']), 0.0001, 'the height is updated to 184 cm, in inches');
    }

    /**
     * The Vitals form shows a pulse as a whole number, so saving it unchanged rounds a pulse
     * answered with a decimal. That still leaves it the response's.
     */
    public function testAPulseRoundedByAnUnchangedSaveStaysTheResponses(): void
    {
        $responseId = $this->response('completed', 0, ['pulse' => 72.4]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        $this->saveVitalsFormUnchanged($vitalsId);

        $this->replaceAnswers($responseId, ['pulse' => 80]);
        $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), 'the pulse is still the response\'s');
        $pulse = QueryUtils::fetchSingleValue('SELECT `pulse` FROM `form_vitals` WHERE `id` = ?', 'pulse', [$vitalsId]);
        $this->assertEqualsWithDelta(80.0, (float) self::text($pulse), 0.000001);
    }

    /**
     * A clinician who changes a pulse of 72.5, shown as 73, to 72 has changed it, though only by
     * half a unit: it is theirs.
     */
    public function testAPulseAClinicianChangesByHalfAUnitIsTheirs(): void
    {
        $responseId = $this->response('completed', 0, ['pulse' => 72.5]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        $this->saveVitalsFormUnchanged($vitalsId, ['pulse' => '72']);

        $this->replaceAnswers($responseId, ['pulse' => 80]);
        $this->assertSame(0, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), 'the pulse is the clinician\'s');
        $pulse = QueryUtils::fetchSingleValue('SELECT `pulse` FROM `form_vitals` WHERE `id` = ?', 'pulse', [$vitalsId]);
        $this->assertEqualsWithDelta(72.0, (float) self::text($pulse), 0.000001, 'the clinician\'s pulse is kept');
    }

    /**
     * A weight correction small enough to move the recomputed BMI by less than a hundredth still
     * makes the BMI the clinician's: it is kept, not cleared with the response's values.
     */
    public function testASmallWeightCorrectionKeepsTheBmiTheFormComputed(): void
    {
        $responseId = $this->response('completed', 0, ['weight' => 70, 'height' => 180]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        $this->saveVitalsFormUnchanged($vitalsId, ['weight' => '154.35']);
        $theirs = $this->vitalsBmi($vitalsId);

        $this->replaceAnswers($responseId, ['weight' => 75, 'height' => 184]);
        $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), 'only the height is the response\'s');
        $this->assertGreaterThan(0.0, $theirs);
        $this->assertEqualsWithDelta($theirs, $this->vitalsBmi($vitalsId), 0.000001, 'the BMI the form computed is kept');
    }

    /**
     * Small readings, such as an infant's, still come back unchanged from a save that changes
     * nothing: the BMI is computed from the weight and height as stored, as the form does.
     */
    public function testAnInfantsVitalsFormSavedUnchangedStaysTheResponses(): void
    {
        $responseId = $this->response('completed', 0, ['weight' => 3, 'height' => 50]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        $this->saveVitalsFormUnchanged($vitalsId);

        $this->replaceAnswers($responseId, ['weight' => 3.5, 'height' => 52]);
        $this->assertSame(2, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), 'both readings are still the response\'s');
        $this->assertEqualsWithDelta(12.94, $this->vitalsBmi($vitalsId), 0.01, 'the BMI follows them');
    }

    /**
     * With no record of what the response wrote, every reading in the form counts as someone
     * else's: recording again fills only the empty columns.
     */
    public function testAVitalsFormWithNoRecordOfWhatTheResponseWroteOnlyGetsItsEmptyColumns(): void
    {
        $responseId = $this->response('completed', 0, ['weight' => 70]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $vitalsId = self::id(QueryUtils::fetchSingleValue('SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ?', 'id', [$responseId]));
        QueryUtils::sqlStatementThrowException('DELETE FROM `questionnaire_vitals_recorded` WHERE `form_vitals_id` = ?', [$vitalsId]);

        $this->replaceAnswers($responseId, ['weight' => 80, 'height' => 180]);
        $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));

        $vitals = QueryUtils::querySingleRow('SELECT `weight`, `height` FROM `form_vitals` WHERE `id` = ?', [$vitalsId]);
        $this->assertIsArray($vitals);
        $this->assertEqualsWithDelta(154.323584, (float) self::text($vitals['weight']), 0.000001, 'the weight already there is left');
        $this->assertEqualsWithDelta(70.866142, (float) self::text($vitals['height']), 0.0001, 'the empty height is filled');
    }

    /**
     * A response linked to an inactive repository row follows the active row with the same
     * questionnaire id, the one the grid shows; with no active row, it keeps the inactive
     * row's own setting.
     */
    public function testAResponseLinkedToAnInactiveRowFollowsTheActiveOne(): void
    {
        $old = QueryUtils::sqlInsert(
            "INSERT INTO `questionnaire_repository` (`name`, `questionnaire_id`, `type`, `active`, `record_observations`) VALUES ('PHPUnit observations deactivated', 'phpunit-observations-deactivated', 'Questionnaire', 0, 1)"
        );
        $current = QueryUtils::sqlInsert(
            "INSERT INTO `questionnaire_repository` (`name`, `questionnaire_id`, `type`, `active`, `record_observations`) VALUES ('PHPUnit observations reimported', 'phpunit-observations-deactivated', 'Questionnaire', 1, 0)"
        );
        try {
            $responseId = $this->response('completed', 0, ['phq9-total' => 14]);
            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_response` SET `questionnaire_foreign_id` = ? WHERE `id` = ?', [$old, $responseId]);
            $this->assertSame(0, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), 'the active row is off');

            QueryUtils::sqlStatementThrowException('DELETE FROM `questionnaire_repository` WHERE `id` = ?', [$current]);
            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_repository` SET `record_observations` = 0 WHERE `id` = ?', [$old]);
            $this->assertSame(0, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')), 'with no active row, the inactive row keeps its setting');
            QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_repository` SET `record_observations` = 1 WHERE `id` = ?', [$old]);
            $this->assertSame(1, QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin')));
        } finally {
            QueryUtils::sqlStatementThrowException('DELETE FROM `questionnaire_repository` WHERE `id` IN (?, ?)', [$old, $current]);
        }
    }

    /**
     * A US Core category (sdoh here) is served beside the survey category, with the Screening
     * Assessment profile, and a patient's own answers name the patient as performer.
     */
    public function testAUsCoreCategoryAndThePatientAsPerformerReachFhir(): void
    {
        $responseId = $this->response('completed', 0, ['phq9-total' => 14]);
        $questionnaire = self::questionnaire();
        $extensions = ObservationExtractionRules::list($questionnaire['extension'] ?? null);
        $extensions[] = [
            'url' => ObservationExtractionRules::CATEGORY_URL,
            'valueCodeableConcept' => ['coding' => [['system' => 'http://hl7.org/fhir/us/core/CodeSystem/us-core-category', 'code' => 'sdoh']]],
        ];
        $questionnaire['extension'] = $extensions;
        QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_response` SET `questionnaire` = ? WHERE `id` = ?', [json_encode($questionnaire), $responseId]);
        QueryUtils::inTransaction(fn(): int => $this->extraction->record($responseId, $this->pid, 'admin'));
        $rows = $this->observations($responseId);

        $listed = (new ObservationService())->search(['form_id' => self::text($rows[0]['form_id']), 'pid' => (string) $this->pid])->getData();
        $this->assertIsArray($listed);
        $record = $listed[0] ?? null;
        $this->assertIsArray($record);
        $observation = (new FhirObservationObservationFormService())->parseOpenEMRRecord($record);
        $this->assertInstanceOf(FHIRObservation::class, $observation);

        $categories = [];
        foreach ($observation->getCategory() as $category) {
            foreach ($category->getCoding() as $coding) {
                $categories[] = $coding->getSystem() . '|' . $coding->getCode();
            }
        }
        $this->assertSame([
            'http://terminology.hl7.org/CodeSystem/observation-category|survey',
            'http://hl7.org/fhir/us/core/CodeSystem/us-core-category|sdoh',
        ], $categories);
        $performers = array_map(fn($reference): string => (string) $reference->getReference(), $observation->getPerformer());
        $this->assertSame(['Patient/' . self::text($record['puuid'])], $performers, 'the patient answered');
    }

    /**
     * A second session on the test database that gives up on a lock after one second. It leaves
     * mysqli's report mode alone: that is process-wide, and OpenEMR's own connection relies on it.
     */
    private static function secondConnection(): \mysqli
    {
        // The same settings OpenEMR's own connection uses, from the site's sqlconf.php.
        $options = DatabaseConnectionOptions::forSite(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'));
        $other = mysqli_init();
        self::assertInstanceOf(\mysqli::class, $other, 'second connection');
        $flags = 0;
        if ($options->sslCaPath !== null) {
            $other->ssl_set(
                $options->sslClientCert['key'] ?? null,
                $options->sslClientCert['cert'] ?? null,
                $options->sslCaPath,
                null,
                null
            );
            $flags = MYSQLI_CLIENT_SSL;
        }
        $connected = $other->real_connect(
            $options->host,
            $options->user,
            $options->password,
            $options->dbname,
            $options->port,
            $options->unixSocket,
            $flags
        );
        self::assertTrue($connected, 'second connection: ' . $other->connect_error);
        self::assertTrue($other->query('SET SESSION innodb_lock_wait_timeout = 1'), 'lock wait timeout');

        return $other;
    }

    private function encounter(): int
    {
        $encounter = QueryUtils::generateId();
        QueryUtils::sqlInsert(
            "INSERT INTO `form_encounter` (`uuid`, `date`, `reason`, `pid`, `encounter`) VALUES (?, NOW(), 'PHPUnit visit', ?, ?)",
            [(new UuidRegistry(['table_name' => 'form_encounter']))->createUuid(), $this->pid, $encounter]
        );
        $this->encounters[] = $encounter;

        return $encounter;
    }

    /**
     * A stored response to a questionnaire that records a PHQ-9 total, one PHQ-9 item and a weight.
     *
     * @param array<string, int|float|string> $answers by linkId
     * @return int questionnaire_response.id
     */
    private function response(string $status, int $encounter, array $answers): int
    {
        $id = QueryUtils::sqlInsert(
            'INSERT INTO `questionnaire_response` (`uuid`, `response_id`, `questionnaire_name`, `patient_id`, `encounter`, `status`, `questionnaire`, `questionnaire_response`)'
            . " VALUES (?, '', 'PHPUnit observations', ?, ?, ?, ?, '')",
            [(new UuidRegistry(['table_name' => 'questionnaire_response']))->createUuid(), $this->pid, $encounter, $status, json_encode(self::questionnaire())]
        );
        QueryUtils::sqlStatementThrowException(
            'UPDATE `questionnaire_response` SET `response_id` = ? WHERE `id` = ?',
            ['phpunit-observations-' . $id, $id]
        );
        $this->replaceAnswers($id, $answers);

        return $id;
    }

    private function setStatus(int $responseId, string $status): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE `questionnaire_response` SET `status` = ? WHERE `id` = ?', [$status, $responseId]);
    }

    /**
     * @param array<string, int|float|string> $answers by linkId
     */
    private function replaceAnswers(int $responseId, array $answers): void
    {
        $items = [];
        foreach ($answers as $linkId => $answer) {
            $items[] = ['linkId' => $linkId, 'answer' => [match ($linkId) {
                'mood' => ['valueCoding' => ['system' => 'http://loinc.org', 'code' => $answer, 'display' => 'Several days']],
                'weight' => ['valueQuantity' => ['value' => $answer, 'code' => 'kg']],
                'height' => ['valueQuantity' => ['value' => $answer, 'code' => 'cm']],
                'pulse' => ['valueQuantity' => ['value' => $answer, 'code' => '/min']],
                default => ['valueInteger' => $answer],
            }]];
        }
        QueryUtils::sqlStatementThrowException(
            'UPDATE `questionnaire_response` SET `questionnaire_response` = ? WHERE `id` = ?',
            [json_encode(['resourceType' => 'QuestionnaireResponse', 'authored' => '2026-11-20T09:30:00Z', 'item' => $items]), $responseId]
        );
    }

    /**
     * Saves the Vitals form as a clinician would from its edit page, changing only $changes.
     * Weight, height, temperature and head circumference go back as stored, from hidden fields
     * (textbox_conversion), and so does blood pressure, which has no display precision. Pulse
     * and respiration go back as whole numbers and oxygen saturation to two decimals, as shown
     * (vitals_textbox.html.twig), and BMI cut to five characters (vitals_bmi.html.twig). On save,
     * C_FormVitals::default_action_process() recomputes BMI from the posted weight and height
     * whenever both are above 0.
     *
     * @param array<string, string> $changes the posted values the clinician changed, by column
     */
    private function saveVitalsFormUnchanged(?int $vitalsId, array $changes = []): void
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `bps`, `bpd`, `weight`, `height`, `temperature`, `pulse`, `respiration`, `BMI`, `head_circ`, `oxygen_saturation` FROM `form_vitals` WHERE `id` = ?',
            [$vitalsId]
        );
        $this->assertIsArray($row);
        $posted = [];
        foreach ($row as $column => $value) {
            $posted[$column] = match (true) {
                !is_numeric($value) => '',
                in_array($column, ['pulse', 'respiration'], true) => number_format((float) $value, 0, '.', ''),
                $column === 'oxygen_saturation' => number_format((float) $value, 2, '.', ''),
                $column === 'BMI' => (float) $value != 0 ? substr((string) $value, 0, 5) : '',
                default => (string) $value,
            };
        }
        $posted = $changes + $posted;
        if ((float) $posted['weight'] > 0 && (float) $posted['height'] > 0) {
            $posted['BMI'] = (string) (((float) $posted['weight'] / (float) $posted['height'] / (float) $posted['height']) * 703);
        }
        $set = implode(', ', array_map(fn(string $column): string => '`' . $column . '` = ?', array_keys($posted)));
        QueryUtils::sqlStatementThrowException(
            'UPDATE `form_vitals` SET ' . $set . ' WHERE `id` = ?',
            [...array_map(fn(string $column, string $value): ?string => $value === '' ? (in_array($column, ['bps', 'bpd'], true) ? null : '0') : $value, array_keys($posted), $posted), $vitalsId]
        );
    }

    private function vitalsBmi(?int $vitalsId): float
    {
        return (float) self::text(QueryUtils::fetchSingleValue('SELECT `BMI` FROM `form_vitals` WHERE `id` = ?', 'BMI', [$vitalsId]));
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function questionnaire(): array
    {
        $flag = ['url' => ObservationExtractionRules::EXTRACT_URL, 'valueBoolean' => true];
        $vitalSigns = [
            'url' => ObservationExtractionRules::CATEGORY_URL,
            'valueCodeableConcept' => ['coding' => [['code' => 'vital-signs']]],
        ];

        return [
            'resourceType' => 'Questionnaire',
            'extension' => [$flag],
            'item' => [
                ['linkId' => 'phq9-total', 'type' => 'integer', 'code' => [['system' => 'http://loinc.org', 'code' => '44261-6', 'display' => 'PHQ-9 total']]],
                ['linkId' => 'mood', 'type' => 'choice', 'code' => [['system' => 'http://loinc.org', 'code' => '44255-8']]],
                ['linkId' => 'weight', 'type' => 'quantity', 'code' => [['system' => 'http://loinc.org', 'code' => '29463-7']], 'extension' => [$vitalSigns]],
                ['linkId' => 'height', 'type' => 'quantity', 'code' => [['system' => 'http://loinc.org', 'code' => '8302-2']], 'extension' => [$vitalSigns]],
                ['linkId' => 'pulse', 'type' => 'quantity', 'code' => [['system' => 'http://loinc.org', 'code' => '8867-4']], 'extension' => [$vitalSigns]],
            ],
        ];
    }

    private static function responseUuid(int $responseId): string
    {
        return 'phpunit-observations-' . $responseId;
    }

    /**
     * @return list<array<mixed>>
     */
    private function observations(int $responseId): array
    {
        return QueryUtils::fetchRecords(
            'SELECT `id`, `form_id`, `encounter`, `user`, `ob_code`, `ob_value`, `ob_value_code_description`, `ob_status`, `ob_type`, `activity`'
            . ' FROM `form_observation` WHERE `questionnaire_response_id` = ? AND `pid` = ? ORDER BY `answer_index`, `id`',
            [$responseId, $this->pid]
        );
    }

    /**
     * @return array{?int, ?int} the form's encounter and whether it is deleted
     */
    private function form(string $formdir, ?int $formId): array
    {
        $row = QueryUtils::querySingleRow(
            'SELECT `encounter`, `deleted` FROM `forms` WHERE `formdir` = ? AND `form_id` = ? AND `pid` = ?',
            [$formdir, $formId, $this->pid]
        );
        $this->assertIsArray($row, 'the ' . $formdir . ' form');

        return [self::id($row['encounter'] ?? null), self::id($row['deleted'] ?? null)];
    }

    /**
     * @param list<array-key> $values
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        $texts = array_map(fn(int|string $value): string => (string) $value, $values);
        sort($texts);

        return $texts;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function id(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? intval($value) : null);
    }
}
