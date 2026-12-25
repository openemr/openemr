<?php

/**
 * Stores the observations recorded from a QuestionnaireResponse.
 *
 * - Vital signs form_vitals holds go in one Vitals form for the response, so that they show
 *   with the patient's other vitals; the rest go in one Observation form for the response.
 * - In the Vitals form, recording again changes only the vital signs the response wrote, and only
 *   while they still hold the value it wrote (questionnaire_vitals_recorded keeps both). A value a
 *   clinician changed, or a vital sign they added, is theirs: it is never overwritten or cleared,
 *   and a form that still holds one is not taken back.
 * - Each observation row is keyed on (response, linkId, answer index) and updated in place when
 *   the response is recorded again. A row whose answer is gone is marked entered-in-error and
 *   made inactive, not deleted. A form left with nothing in it is marked deleted.
 * - A form a clinician deleted stays deleted: recording again neither restores it nor writes into
 *   it. Its observations are made inactive, so FHIR, which serves active rows, drops them too.
 * - Both forms are in the response's encounter, or in none (encounter 0).
 * - An observation someone linked to the response by hand on the Observation form (it has no
 *   linkId) is never changed, moved or taken over.
 * - What can't be stored is logged: a vital sign Vitals can't hold, and an item in a code system
 *   with no code type here.
 *
 * It starts no transaction: called inside the caller's, it is undone with it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Questionnaire\Observation;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\BmiCategory;
use OpenEMR\Common\Uuid\UuidMapping;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\CodeTypesService;
use OpenEMR\Services\FHIR\Observation\FhirObservationVitalsService;
use OpenEMR\Services\ObservationFormIds;

final readonly class ObservationExtractionWriter
{
    private const OBSERVATION_FORMDIR = 'observation';
    private const VITALS_FORMDIR = 'vitals';
    private const ENTERED_IN_ERROR = 'entered-in-error';
    private const TEXT_LENGTH = 255;

    /**
     * Rows recorded from a response's answers carry the item's linkId; one someone linked to
     * the response by hand on the Observation form has none, and is never changed here.
     */
    private const RECORDED = '`questionnaire_item_link_id` IS NOT NULL';

    public function __construct(
        private CodeTypesService $codeTypes = new CodeTypesService(),
        private ObservationFormIds $formIds = new ObservationFormIds(),
    ) {
    }

    /**
     * @param list<ExtractedObservation> $observations
     * @param bool $updateOnly only update what the response has live in the chart, adding no
     *     observation or vitals it does not already have: what a questionnaire turned off in
     *     Questionnaire Availability may still write
     * @return int how many observations and vital signs are recorded for the response
     */
    public function write(RecordedResponse $response, array $observations, bool $updateOnly = false): int
    {
        $skipped = [];
        [$vitals, $others] = self::splitVitals($observations, [], $skipped);
        foreach (array_unique($skipped) as $linkId) {
            ServiceContainer::getLogger()->warning(
                'A questionnaire answer coded as a vital sign was not recorded: Vitals cannot hold it (no unit, a unit that does not convert, or a second answer for the same vital sign), and FHIR serves those codes only as vital signs.',
                ['questionnaireResponseId' => $response->id, 'linkId' => $linkId]
            );
        }
        $unstoredSystems = [];
        $count = $this->writeObservations($response, $others, $unstoredSystems, $updateOnly)
            + $this->writeVitals($response, $vitals, $updateOnly);
        foreach (array_keys($unstoredSystems) as $system) {
            ServiceContainer::getLogger()->warning(
                'Questionnaire items coded in a system with no code type here were not recorded; add a code type for the system to record them.',
                ['questionnaireResponseId' => $response->id, 'system' => $system]
            );
        }

        return $count;
    }

    /**
     * Moves what was recorded from the response into the encounter, with the response. An
     * observation someone linked to the response by hand is left where it is.
     */
    public function moveToEncounter(int $responseId, int $pid, int $encounter): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `form_observation` SET `encounter` = ? WHERE `questionnaire_response_id` = ? AND `pid` = ? AND ' . self::RECORDED,
            [$encounter, $responseId, $pid]
        );
        QueryUtils::sqlStatementThrowException(
            'UPDATE `forms` AS f JOIN (SELECT DISTINCT `form_id` FROM `form_observation`'
            . ' WHERE `questionnaire_response_id` = ? AND `pid` = ? AND ' . self::RECORDED . ') AS o ON o.`form_id` = f.`form_id`'
            . ' SET f.`encounter` = ? WHERE f.`formdir` = ? AND f.`pid` = ?',
            [$responseId, $pid, $encounter, self::OBSERVATION_FORMDIR, $pid]
        );
        QueryUtils::sqlStatementThrowException(
            'UPDATE `forms` AS f JOIN `form_vitals` AS v ON v.`id` = f.`form_id`'
            . ' SET f.`encounter` = ? WHERE f.`formdir` = ? AND f.`pid` = ? AND v.`questionnaire_response_id` = ? AND v.`pid` = ?',
            [$encounter, self::VITALS_FORMDIR, $pid, $responseId, $pid]
        );
    }

    /**
     * The vital signs form_vitals holds, by column (the first answer for a column wins), and the
     * other observations.
     *
     * An answer coded as a vital sign that Vitals can't hold is left out, because FHIR serves
     * those codes only as vital signs, which an Observation form row is not; it stays in the
     * response. A panel keeps its other members and is left out when it has none. A vital sign
     * panel's other members are kept without it, for the same reason.
     *
     * @param list<ExtractedObservation> $observations
     * @param array<string, string> $vitals the columns already filled, by column
     * @param list<string> $skipped the linkIds of the vital signs left out, added to
     * @return array{array<string, string>, list<ExtractedObservation>}
     */
    private static function splitVitals(array $observations, array $vitals, array &$skipped): array
    {
        $others = [];
        foreach ($observations as $observation) {
            if ($observation->valueType === ExtractedValueType::Panel) {
                [$vitals, $members] = self::splitVitals($observation->members, $vitals, $skipped);
                if ($members === []) {
                    continue;
                }
                if (VitalSignColumns::isVitalSign($observation->rule)) {
                    array_push($others, ...$members);
                } else {
                    $others[] = $observation->withMembers($members);
                }
                continue;
            }
            $vital = VitalSignColumns::columnFor($observation);
            if ($vital !== null && !isset($vitals[$vital[0]])) {
                $vitals[$vital[0]] = $vital[1];
            } elseif (VitalSignColumns::isVitalSign($observation->rule)) {
                $skipped[] = $observation->rule->linkId;
            } else {
                $others[] = $observation;
            }
        }

        return [$vitals, $others];
    }

    /**
     * @param list<ExtractedObservation> $observations
     * @param array<string, true> $unstoredSystems the code systems with no code type here, added to
     */
    private function writeObservations(RecordedResponse $response, array $observations, array &$unstoredSystems, bool $updateOnly = false): int
    {
        // A plain read: the response row record() locks already makes recordings of one response
        // take turns. Locking here would take a gap lock on a first recording, which two first
        // recordings of different responses share and then deadlock on with their inserts.
        $existing = QueryUtils::fetchRecords(
            'SELECT `id`, `form_id`, `questionnaire_item_link_id`, `answer_index`, `ob_status`, `activity` FROM `form_observation`'
            . ' WHERE `questionnaire_response_id` = ? AND `pid` = ? AND ' . self::RECORDED,
            [$response->id, $response->pid]
        );
        $rowIds = [];
        $formId = null;
        foreach ($existing as $row) {
            $id = self::int($row['id'] ?? null);
            $index = self::int($row['answer_index'] ?? null);
            if ($id === null) {
                continue;
            }
            $formId ??= self::int($row['form_id'] ?? null);
            if ($index !== null) {
                $rowIds[self::key(self::text($row['questionnaire_item_link_id'] ?? null), $index)] = $id;
            }
        }

        if ($formId !== null && $this->deletedByHand($response, $formId, $existing)) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE `form_observation` SET `activity` = 0 WHERE `questionnaire_response_id` = ? AND `pid` = ? AND ' . self::RECORDED,
                [$response->id, $response->pid]
            );

            return 0;
        }

        // Update only: the rows still live in the chart, by key(). Nothing else is written.
        $liveKeys = null;
        if ($updateOnly) {
            $liveKeys = [];
            foreach ($existing as $row) {
                $index = self::int($row['answer_index'] ?? null);
                if ($index !== null && self::int($row['activity'] ?? null) === 1 && ($row['ob_status'] ?? null) !== self::ENTERED_IN_ERROR) {
                    $liveKeys[self::key(self::text($row['questionnaire_item_link_id'] ?? null), $index)] = true;
                }
            }
        }

        $kept = [];
        foreach ($observations as $observation) {
            $this->saveWithMembers($response, $formId, $observation, null, $rowIds, $kept, $unstoredSystems, $liveKeys);
        }

        foreach ($existing as $row) {
            $id = self::int($row['id'] ?? null);
            if ($id !== null && !isset($kept[$id]) && ($row['ob_status'] ?? null) !== self::ENTERED_IN_ERROR) {
                QueryUtils::sqlStatementThrowException(
                    'UPDATE `form_observation` SET `ob_status` = ?, `activity` = 0 WHERE `id` = ?',
                    [self::ENTERED_IN_ERROR, $id]
                );
            }
        }
        if ($formId !== null) {
            $this->updateForm($response, $formId, self::OBSERVATION_FORMDIR, $kept !== []);
        }

        return count($kept);
    }

    /**
     * Whether a clinician deleted the response's Observations form. This writer deletes the form
     * only once every row in it is entered in error; a form deleted with a row still in another
     * status was deleted by hand. Its rows are then made inactive but keep their status, so the
     * form still reads as deleted by hand on every later recording.
     *
     * @param list<array<mixed>> $existing the response's recorded rows
     */
    private function deletedByHand(RecordedResponse $response, int $formId, array $existing): bool
    {
        if (!$this->formIsDeleted($response, $formId, self::OBSERVATION_FORMDIR)) {
            return false;
        }
        foreach ($existing as $row) {
            if (($row['ob_status'] ?? null) !== self::ENTERED_IN_ERROR) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the form is deleted. A locking read, held until the recording commits: a clinician's
     * delete of the form committed after a plain read here would be undone when the form is
     * updated below, so the delete waits instead, and then finds the form as recorded. The
     * response's rows are still read unlocked (see writeObservations()); this locks one forms row
     * by its primary key, after the response, the order a filing takes them in too. The row is
     * found with a plain read first: a locking read through the non-unique form_id index would
     * also lock the gap below the entry, which a recording that then adds a form of its own can
     * deadlock on with another one doing the same.
     */
    private function formIsDeleted(RecordedResponse $response, int $formId, string $formdir): bool
    {
        $formsId = self::int(QueryUtils::fetchSingleValue(
            'SELECT `id` FROM `forms` WHERE `formdir` = ? AND `form_id` = ? AND `pid` = ? ORDER BY `id` LIMIT 1',
            'id',
            [$formdir, $formId, $response->pid]
        ));
        if ($formsId === null) {
            return false;
        }
        $deleted = QueryUtils::fetchSingleValue(
            'SELECT `deleted` FROM `forms` WHERE `id` = ? FOR UPDATE',
            'deleted',
            [$formsId]
        );

        return is_numeric($deleted) && (int) $deleted !== 0;
    }

    /**
     * Saves the observation and, under it, each of its members, at any depth. A panel whose
     * code system has no code type here is not saved, but its members still are, under the
     * nearest panel that was.
     *
     * @param ?int $formId the response's Observations form; created with the first row saved
     * @param array<string, int> $rowIds existing row ids by key()
     * @param array<int, true> $kept the ids of the rows saved, added to
     * @param array<string, true> $unstoredSystems the code systems with no code type here, added to
     * @param ?array<string, true> $liveKeys when set, only the observations with these keys are
     *     saved: the rows the response still has live
     */
    private function saveWithMembers(RecordedResponse $response, ?int &$formId, ExtractedObservation $observation, ?int $parentId, array $rowIds, array &$kept, array &$unstoredSystems, ?array $liveKeys = null): void
    {
        $id = null;
        if ($liveKeys === null || isset($liveKeys[self::key($observation->rule->linkId, $observation->answerIndex)])) {
            $id = $this->saveObservation($response, $formId, $observation, $parentId, $rowIds);
            if ($id !== null) {
                $kept[$id] = true;
            } elseif (!$observation->rule->isGroup) {
                // A panel's code is only a heading; an answer that can't be stored is a lost value.
                $unstoredSystems[$observation->rule->codeSystem] = true;
            }
        }
        foreach ($observation->members as $member) {
            $this->saveWithMembers($response, $formId, $member, $id ?? $parentId, $rowIds, $kept, $unstoredSystems, $liveKeys);
        }
    }

    /**
     * Inserts or updates the observation's row.
     *
     * @param ?int $formId the response's Observations form; created here when it has none yet, so
     *     a response with nothing that can be stored gets no form
     * @param array<string, int> $rowIds existing row ids by key()
     * @return ?int the row id; null when the observation's code system has no code type here
     */
    private function saveObservation(RecordedResponse $response, ?int &$formId, ExtractedObservation $observation, ?int $parentId, array $rowIds): ?int
    {
        $rule = $observation->rule;
        $codeType = $this->codeTypes->getCodeTypeForSystemUrl($rule->codeSystem);
        if ($codeType === null || $codeType === '') {
            return null;
        }
        if ($formId === null) {
            $formId = $this->formIds->next();
            $this->addForm($response, $formId, self::OBSERVATION_FORMDIR, 'Observations from ' . $response->questionnaireName);
        }
        [$value, $unit, $valueDescription] = $this->value($observation);
        $columns = [
            'form_id' => $formId,
            'pid' => $response->pid,
            'encounter' => $response->encounter,
            'user' => $response->answeredBy ?? '',
            'groupname' => 'Default',
            'authorized' => $response->answeredBy !== null ? 1 : 0,
            'activity' => 1,
            'date' => $response->authored,
            'code' => $codeType . ':' . $rule->code,
            'code_type' => $codeType,
            'ob_code' => $rule->code,
            'description' => self::cut($rule->display),
            'observation' => '',
            'ob_type' => $rule->category,
            // A US Core category (such as sdoh), which FHIR serves beside the survey category.
            'category' => $rule->usCoreCategory,
            'ob_status' => $response->status,
            'ob_value' => $value,
            'ob_unit' => $unit,
            'ob_value_code_description' => $valueDescription,
            'parent_observation_id' => $parentId,
            'questionnaire_response_id' => $response->id,
            'questionnaire_item_link_id' => $rule->linkId,
            'answer_index' => $observation->answerIndex,
        ];
        $set = implode(', ', array_map(fn(string $column): string => '`' . $column . '` = ?', array_keys($columns)));
        $id = $rowIds[self::key($rule->linkId, $observation->answerIndex)] ?? null;
        if ($id !== null) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE `form_observation` SET ' . $set . ' WHERE `id` = ?',
                [...array_values($columns), $id]
            );

            return $id;
        }

        return QueryUtils::sqlInsert(
            'INSERT INTO `form_observation` SET `uuid` = ?, ' . $set,
            [(new UuidRegistry(['table_name' => 'form_observation']))->createUuid(), ...array_values($columns)]
        );
    }

    /**
     * The row's value, unit and value description.
     *
     * @return array{string, string, ?string}
     */
    private function value(ExtractedObservation $observation): array
    {
        return match ($observation->valueType) {
            ExtractedValueType::Quantity => [$observation->value, $observation->unit ?? '', null],
            ExtractedValueType::Text => [self::cut($observation->value), '', null],
            ExtractedValueType::Panel => ['', '', null],
            ExtractedValueType::Coding => $this->codedValue($observation),
        };
    }

    /**
     * A coding in a system with a code type here is stored as "TYPE:code" with its display;
     * one in any other system is stored as its display text.
     *
     * @return array{string, string, ?string}
     */
    private function codedValue(ExtractedObservation $observation): array
    {
        $codeType = $observation->valueSystem !== '' ? $this->codeTypes->getCodeTypeForSystemUrl($observation->valueSystem) : null;
        $display = $observation->valueDisplay !== '' ? $observation->valueDisplay : $observation->value;
        if ($codeType === null || $codeType === '') {
            return [self::cut($display), '', null];
        }

        return [self::cut($codeType . ':' . $observation->value), '', self::cut($display)];
    }

    /**
     * Writes the response's vital signs into its Vitals form. In an existing form, a vital sign
     * the response wrote is updated or cleared only while it still holds the value written; one
     * a clinician changed or added is left as it is, and stays theirs. An empty column is filled
     * only when not $updateOnly. When the response no longer holds any vital sign, the form is
     * taken back, unless a clinician's reading is in it: then only the response's values are
     * cleared, and the form stays theirs.
     *
     * While the response holds both weight and height, the form also holds the BMI the Vitals
     * form computes from them (see bmi()), as the response's, in place of any BMI answer: the
     * Vitals form recomputes BMI on every save, so an answered BMI would read as an edit. A
     * clinician's weight or height makes the BMI theirs as well.
     *
     * @param array<string, string> $vitals by column
     * @return int how many answered vital signs the form holds, not counting a computed BMI
     */
    private function writeVitals(RecordedResponse $response, array $vitals, bool $updateOnly = false): int
    {
        $bmi = self::bmi($vitals);
        // A plain read, for the reason writeObservations() gives.
        $row = QueryUtils::querySingleRow(
            'SELECT `id`, `activity`, ' . self::vitalColumnList() . ' FROM `form_vitals` WHERE `questionnaire_response_id` = ? AND `pid` = ? ORDER BY `id` LIMIT 1',
            [$response->id, $response->pid]
        );
        $id = is_array($row) ? self::int($row['id'] ?? null) : null;
        // This writer makes the row inactive when it deletes the form; a deleted form whose row
        // is still active was deleted by a clinician, and is left as they left it. FHIR serves
        // no vital sign from a deleted form.
        if (
            $id !== null && self::int($row['activity'] ?? null) !== 0
            && $this->formIsDeleted($response, $id, self::VITALS_FORMDIR)
        ) {
            return 0;
        }
        // Update only: vitals the response has live are kept up to date; none are added, and a
        // row that was taken back stays taken back.
        if ($updateOnly && ($id === null || self::int($row['activity'] ?? null) !== 1)) {
            return 0;
        }
        if ($id === null) {
            return $vitals === [] ? 0 : $this->addVitals($response, $vitals, $bmi);
        }

        // The form exists: lock its row and compare against what is committed now, so a
        // clinician's edit saved since the plain read isn't overwritten. A locking read of an
        // existing row by its id takes no gap lock.
        $row = QueryUtils::querySingleRow(
            'SELECT ' . self::vitalColumnList() . ' FROM `form_vitals` WHERE `id` = ? FOR UPDATE',
            [$id]
        ) ?: [];
        $recorded = $this->recordedVitals($id);
        $set = [];
        $held = [];
        $edited = [];
        $notRecorded = [];
        $theirs = false;
        foreach (VitalSignColumns::all() as $column) {
            $current = $row[$column] ?? null;
            if (array_key_exists($column, $recorded)) {
                if ($recorded[$column] === null || !self::sameReading($column, $current, $recorded[$column])) {
                    // Edited since the response wrote it: the clinician's from now on. Its record
                    // stays, marked edited, so a later clear isn't taken for an empty column and
                    // filled again, and a value set back to the response's isn't taken for the
                    // response's.
                    $theirs = $theirs || self::isReading($current);
                    $edited[] = $column;
                    if (isset($vitals[$column]) && !self::sameReading($column, $current, $vitals[$column])) {
                        $notRecorded[] = $column;
                    }
                    continue;
                }
                $set[$column] = $vitals[$column] ?? self::noReading($column);
                if (isset($vitals[$column])) {
                    $held[] = $column;
                }
                continue;
            }
            if (self::isReading($current)) {
                // A reading the response never wrote.
                $theirs = true;
                continue;
            }
            if (isset($vitals[$column]) && !$updateOnly) {
                $set[$column] = $vitals[$column];
                $held[] = $column;
            }
        }
        $bmiHeld = in_array('BMI', $held, true);
        if (
            array_key_exists('BMI', $recorded) && !in_array('BMI', $edited, true)
            && (in_array('weight', $edited, true) || in_array('height', $edited, true))
        ) {
            // The Vitals form recomputed the BMI from the clinician's weight or height, so it is
            // theirs too, even when the change moved it by less than sameReading() notices.
            unset($set['BMI']);
            $held = array_values(array_diff($held, ['BMI']));
            $edited[] = 'BMI';
            $theirs = $theirs || self::isReading($row['BMI'] ?? null);
            if (isset($vitals['BMI']) && !self::sameReading('BMI', $row['BMI'] ?? null, $vitals['BMI'])) {
                $notRecorded[] = 'BMI';
            }
        } elseif (
            // The BMI follows the weight and height while the response holds both, in place of
            // any BMI answer, unless a clinician's BMI is in the form. It isn't a vital sign the
            // response adds, so it is written even when $updateOnly.
            $bmi !== null && in_array('weight', $held, true) && in_array('height', $held, true)
            && !in_array('BMI', $edited, true)
            && ($bmiHeld || array_key_exists('BMI', $recorded) || !self::isReading($row['BMI'] ?? null))
        ) {
            $set['BMI'] = $bmi;
            if (!$bmiHeld) {
                $held[] = 'BMI';
            }
        }
        if (array_key_exists('BMI', $set)) {
            // As the Vitals form does whenever it sets the BMI.
            $set['BMI_status'] = self::bmiStatus($set['BMI']);
        }
        // A BMI the response holds without having answered it was computed.
        $computed = in_array('BMI', $held, true) && !isset($vitals['BMI']) ? 1 : 0;
        if ($notRecorded !== []) {
            ServiceContainer::getLogger()->warning(
                "Questionnaire answers for vital signs a clinician edited in the Vitals form were not recorded there; the clinician's values are kept, and the answers stay in the questionnaire response.",
                ['questionnaireResponseId' => $response->id, 'columns' => $notRecorded]
            );
        }

        if ($held === []) {
            if ($theirs) {
                // Clear what the response wrote, and leave the form to the clinician.
                $this->updateVitals($id, $set);
                $this->rememberVitals($id, [], $edited);

                return 0;
            }
            // Taken back. The values stay, still the response's, so completing it again picks
            // them up; a column a clinician edited is marked edited.
            foreach ($edited as $column) {
                QueryUtils::sqlStatementThrowException(
                    'UPDATE `questionnaire_vitals_recorded` SET `recorded_value` = NULL WHERE `form_vitals_id` = ? AND `vital_column` = ?',
                    [$id, $column]
                );
            }
            QueryUtils::sqlStatementThrowException('UPDATE `form_vitals` SET `activity` = 0 WHERE `id` = ?', [$id]);
            $this->updateForm($response, $id, self::VITALS_FORMDIR, false);

            return 0;
        }

        // The form has one date and author for all its readings. While it holds a clinician's
        // reading, it keeps theirs: the response's readings would otherwise lend that reading the
        // response's time and author.
        $this->updateVitals($id, ($theirs ? ['activity' => 1] : self::measuredBy($response)) + $set);
        $this->updateForm($response, $id, self::VITALS_FORMDIR, true);
        $this->rememberVitals($id, $held, $edited);

        return count($held) - $computed;
    }

    /**
     * A new Vitals form for the response, with every column set: an unanswered one is empty.
     *
     * @param non-empty-array<string, string> $vitals by column
     * @param ?string $bmi the BMI computed from the weight and height, if both are answered
     */
    private function addVitals(RecordedResponse $response, array $vitals, ?string $bmi): int
    {
        $count = count($vitals);
        if ($bmi !== null) {
            $vitals['BMI'] = $bmi;
        }
        $columns = self::measuredBy($response);
        foreach (VitalSignColumns::all() as $column) {
            $columns[$column] = $vitals[$column] ?? self::noReading($column);
        }
        $columns['BMI_status'] = self::bmiStatus($columns['BMI'] ?? null);
        $set = implode(', ', array_map(fn(string $column): string => '`' . $column . '` = ?', array_keys($columns)));
        $uuid = (new UuidRegistry(['table_name' => 'form_vitals']))->createUuid();
        $id = QueryUtils::sqlInsert(
            'INSERT INTO `form_vitals` SET `uuid` = ?, `pid` = ?, `questionnaire_response_id` = ?, ' . $set,
            [$uuid, $response->pid, $response->id, ...array_values($columns)]
        );
        $this->addForm($response, $id, self::VITALS_FORMDIR, 'Vitals');
        $this->mapVitalsForFhir($uuid);
        $this->rememberVitals($id, array_keys($vitals));

        return $count;
    }

    /**
     * Who measured them, as for observations: the staff member who answered, or no one for a
     * patient's answers, never the reviewer who accepted them.
     *
     * @return array<string, int|string>
     */
    private static function measuredBy(RecordedResponse $response): array
    {
        return [
            'date' => $response->authored,
            'user' => $response->answeredBy ?? '',
            'groupname' => 'Default',
            'authorized' => $response->answeredBy !== null ? 1 : 0,
            'activity' => 1,
        ];
    }

    /**
     * @param array<string, int|string|null> $columns
     */
    private function updateVitals(int $id, array $columns): void
    {
        if ($columns === []) {
            return;
        }
        $set = implode(', ', array_map(fn(string $column): string => '`' . $column . '` = ?', array_keys($columns)));
        QueryUtils::sqlStatementThrowException(
            'UPDATE `form_vitals` SET ' . $set . ' WHERE `id` = ?',
            [...array_values($columns), $id]
        );
    }

    /**
     * The vital signs the response wrote into the Vitals form, and the value each was stored as:
     * null once a clinician has edited it.
     *
     * @return array<string, ?string> by column
     */
    private function recordedVitals(int $id): array
    {
        $recorded = [];
        foreach (QueryUtils::fetchRecords('SELECT `vital_column`, `recorded_value` FROM `questionnaire_vitals_recorded` WHERE `form_vitals_id` = ?', [$id]) as $row) {
            $value = $row['recorded_value'] ?? null;
            $recorded[self::text($row['vital_column'] ?? null)] = is_string($value) ? $value : null;
        }

        return $recorded;
    }

    /**
     * Records which vital signs the response now holds in the Vitals form, each with the value
     * as the database stored it, so a later edit by hand shows up as a different value.
     *
     * @param list<string> $columns
     * @param list<string> $edited columns a clinician edited, kept with no value: edited for good
     */
    private function rememberVitals(int $id, array $columns, array $edited = []): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `questionnaire_vitals_recorded` WHERE `form_vitals_id` = ?', [$id]);
        foreach ($edited as $column) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO `questionnaire_vitals_recorded` (`form_vitals_id`, `vital_column`, `recorded_value`) VALUES (?, ?, NULL)',
                [$id, $column]
            );
        }
        if ($columns === []) {
            return;
        }
        $row = QueryUtils::querySingleRow('SELECT ' . self::vitalColumnList() . ' FROM `form_vitals` WHERE `id` = ?', [$id]);
        foreach ($columns as $column) {
            $value = is_array($row) ? ($row[$column] ?? null) : null;
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO `questionnaire_vitals_recorded` (`form_vitals_id`, `vital_column`, `recorded_value`) VALUES (?, ?, ?)',
                // Never null, which marks an edited column.
                [$id, $column, is_scalar($value) ? (string) $value : '']
            );
        }
    }

    private static function vitalColumnList(): string
    {
        return implode(', ', array_map(fn(string $column): string => '`' . $column . '`', VitalSignColumns::all()));
    }

    /**
     * What an unanswered vital sign column holds: null for blood pressure, 0 for the rest.
     */
    private static function noReading(string $column): ?int
    {
        return in_array($column, ['bps', 'bpd'], true) ? null : 0;
    }

    /**
     * Whether a column still holds the value the response wrote, allowing for what saving the
     * Vitals form without changing a reading does to it. Weight, height, temperature, head
     * circumference and blood pressure go back as stored. Pulse and respiration are shown and
     * posted back as whole numbers, so either value matches, as stored or rounded the way the
     * form rounds it. Numbers otherwise match to a hundredth, which covers a BMI the form posts
     * cut to five characters.
     */
    private static function sameReading(string $column, mixed $current, ?string $recorded): bool
    {
        if (is_numeric($current) && is_numeric($recorded)) {
            $current = (float) $current;
            $recorded = (float) $recorded;
            if (abs($current - $recorded) < 0.01) {
                return true;
            }

            return in_array($column, ['pulse', 'respiration'], true) && abs($current - round($recorded)) < 0.01;
        }

        return (is_scalar($current) ? trim((string) $current) : '') === trim($recorded ?? '');
    }

    /**
     * The BMI the Vitals form stores when it is saved: weight in pounds over height in inches
     * squared, times 703, from the weight and height as stored, which the form posts back from
     * hidden fields. The form recomputes it on every save, so a save that changes nothing stores
     * this same value. Null unless both are answered.
     *
     * @param array<string, string> $vitals by column
     */
    private static function bmi(array $vitals): ?string
    {
        $weight = $vitals['weight'] ?? null;
        $height = $vitals['height'] ?? null;
        if (!is_numeric($weight) || !is_numeric($height)) {
            return null;
        }
        // As stored, to six decimals.
        $weight = round((float) $weight, 6);
        $height = round((float) $height, 6);
        if ($weight <= 0 || $height <= 0) {
            return null;
        }

        return number_format($weight / $height / $height * 703, 6, '.', '');
    }

    /**
     * The BMI category the Vitals form stores next to a BMI it sets, or none for no reading.
     */
    private static function bmiStatus(int|string|null $bmi): string
    {
        return is_numeric($bmi) && (float) $bmi > 0 ? (BmiCategory::fromBmi((float) $bmi)->value ?? '') : '';
    }

    /**
     * The FHIR Observation ids for a new form_vitals row, one per vital sign code, as a
     * VitalsService save creates them; FHIR lists no vital sign without one. The writer does
     * not save through VitalsService, whose constructor commits the caller's transaction.
     */
    private function mapVitalsForFhir(string $uuid): void
    {
        $paths = [];
        foreach (FhirObservationVitalsService::COLUMN_MAPPINGS as $mapping) {
            $paths[] = 'category=' . FhirObservationVitalsService::CATEGORY . '&code=' . $mapping['code'];
        }
        UuidMapping::createMappingRecordForResourcePaths($uuid, 'Observation', 'form_vitals', array_values(array_unique($paths)));
    }

    private function addForm(RecordedResponse $response, int $formId, string $formdir, string $name): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO `forms` (`date`, `encounter`, `form_name`, `form_id`, `pid`, `user`, `groupname`, `authorized`, `deleted`, `formdir`)'
            . " VALUES (NOW(), ?, ?, ?, ?, ?, 'Default', 1, 0, ?)",
            [$response->encounter, $name, $formId, $response->pid, $response->recordedBy, $formdir]
        );
    }

    private function updateForm(RecordedResponse $response, int $formId, string $formdir, bool $hasRows): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `forms` SET `encounter` = ?, `deleted` = ? WHERE `formdir` = ? AND `form_id` = ? AND `pid` = ?',
            [$response->encounter, $hasRows ? 0 : 1, $formdir, $formId, $response->pid]
        );
    }

    private static function key(string $linkId, int $answerIndex): string
    {
        return $linkId . "\0" . $answerIndex;
    }

    private static function cut(string $text): string
    {
        return mb_substr($text, 0, self::TEXT_LENGTH);
    }

    /**
     * Whether a stored vital sign column holds a reading: the writer stores null (blood
     * pressure) or 0 (the rest) for a vital sign that was not answered. No column here takes 0
     * as a real measurement: blood pressure, pulse, respiration, oxygen saturation, BMI,
     * weight, height, head circumference and temperature.
     */
    private static function isReading(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        return !is_numeric($value) || (float) $value !== 0.0;
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? intval($value) : null);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
