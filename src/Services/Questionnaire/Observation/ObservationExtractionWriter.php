<?php

/**
 * Stores the observations recorded from a QuestionnaireResponse.
 *
 * - Vital signs form_vitals holds go in one Vitals form for the response, so that they show
 *   with the patient's other vitals; the rest go in one Observation form for the response.
 * - Each observation row is keyed on (response, linkId, answer index) and updated in place when
 *   the response is recorded again. A row whose answer is gone is marked entered-in-error and
 *   made inactive, not deleted. A form left with nothing in it is marked deleted.
 * - Both forms are in the response's encounter, or in none (encounter 0).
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

use OpenEMR\Common\Database\QueryUtils;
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

    public function __construct(
        private CodeTypesService $codeTypes = new CodeTypesService(),
        private ObservationFormIds $formIds = new ObservationFormIds(),
    ) {
    }

    /**
     * @param list<ExtractedObservation> $observations
     * @return int how many observations and vital signs are recorded for the response
     */
    public function write(RecordedResponse $response, array $observations): int
    {
        [$vitals, $others] = self::splitVitals($observations);

        return $this->writeObservations($response, $others) + $this->writeVitals($response, $vitals);
    }

    /**
     * Moves what was recorded from the response into the encounter, with the response.
     */
    public function moveToEncounter(int $responseId, int $pid, int $encounter): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `form_observation` SET `encounter` = ? WHERE `questionnaire_response_id` = ? AND `pid` = ?',
            [$encounter, $responseId, $pid]
        );
        QueryUtils::sqlStatementThrowException(
            'UPDATE `forms` AS f JOIN (SELECT DISTINCT `form_id` FROM `form_observation`'
            . ' WHERE `questionnaire_response_id` = ? AND `pid` = ?) AS o ON o.`form_id` = f.`form_id`'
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
     * other observations. A panel keeps its members that are not vital signs, and is left out
     * when all of them are.
     *
     * @param list<ExtractedObservation> $observations
     * @param array<string, string> $vitals the columns already filled, by column
     * @return array{array<string, string>, list<ExtractedObservation>}
     */
    private static function splitVitals(array $observations, array $vitals = []): array
    {
        $others = [];
        foreach ($observations as $observation) {
            if ($observation->valueType === ExtractedValueType::Panel) {
                [$vitals, $members] = self::splitVitals($observation->members, $vitals);
                if ($members !== []) {
                    $others[] = $observation->withMembers($members);
                }
                continue;
            }
            $vital = VitalSignColumns::columnFor($observation);
            if ($vital === null || isset($vitals[$vital[0]])) {
                // Not one Vitals holds, or a further answer for a column the first one filled:
                // recorded as an observation, so no measurement is lost.
                $others[] = $observation;
            } else {
                $vitals[$vital[0]] = $vital[1];
            }
        }

        return [$vitals, $others];
    }

    /**
     * @param list<ExtractedObservation> $observations
     */
    private function writeObservations(RecordedResponse $response, array $observations): int
    {
        // A plain read: the response row record() locks already makes recordings of one response
        // take turns. Locking here would take a gap lock on a first recording, which two first
        // recordings of different responses share and then deadlock on with their inserts.
        $existing = QueryUtils::fetchRecords(
            'SELECT `id`, `form_id`, `questionnaire_item_link_id`, `answer_index`, `ob_status` FROM `form_observation`'
            . ' WHERE `questionnaire_response_id` = ? AND `pid` = ?',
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

        $kept = [];
        foreach ($observations as $observation) {
            $this->saveWithMembers($response, $formId, $observation, null, $rowIds, $kept);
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
     * Saves the observation and, under it, each of its members, at any depth. A panel whose
     * code system has no code type here is not saved, but its members still are, under the
     * nearest panel that was.
     *
     * @param ?int $formId the response's Observations form; created with the first row saved
     * @param array<string, int> $rowIds existing row ids by key()
     * @param array<int, true> $kept the ids of the rows saved, added to
     */
    private function saveWithMembers(RecordedResponse $response, ?int &$formId, ExtractedObservation $observation, ?int $parentId, array $rowIds, array &$kept): void
    {
        $id = $this->saveObservation($response, $formId, $observation, $parentId, $rowIds);
        if ($id !== null) {
            $kept[$id] = true;
        }
        foreach ($observation->members as $member) {
            $this->saveWithMembers($response, $formId, $member, $id ?? $parentId, $rowIds, $kept);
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
     * @param array<string, string> $vitals by column
     */
    private function writeVitals(RecordedResponse $response, array $vitals): int
    {
        // A plain read, for the reason writeObservations() gives.
        $id = self::int(QueryUtils::fetchSingleValue(
            'SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ? AND `pid` = ? ORDER BY `id` LIMIT 1',
            'id',
            [$response->id, $response->pid]
        ));
        if ($vitals === []) {
            if ($id !== null) {
                $this->updateForm($response, $id, self::VITALS_FORMDIR, false);
            }

            return 0;
        }

        // Every column a vital sign can go in is set, so one no longer answered is cleared.
        $columns = [
            'date' => $response->authored,
            // Who measured them, as for observations: the staff member who answered, or no one
            // for a patient's answers, never the reviewer who accepted them.
            'user' => $response->answeredBy ?? '',
            'groupname' => 'Default',
            'authorized' => $response->answeredBy !== null ? 1 : 0,
            'activity' => 1,
        ];
        foreach (VitalSignColumns::all() as $column) {
            $columns[$column] = $vitals[$column] ?? (in_array($column, ['bps', 'bpd'], true) ? null : 0);
        }
        $set = implode(', ', array_map(fn(string $column): string => '`' . $column . '` = ?', array_keys($columns)));
        if ($id !== null) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE `form_vitals` SET ' . $set . ' WHERE `id` = ?',
                [...array_values($columns), $id]
            );
            $this->updateForm($response, $id, self::VITALS_FORMDIR, true);
        } else {
            $uuid = (new UuidRegistry(['table_name' => 'form_vitals']))->createUuid();
            $id = QueryUtils::sqlInsert(
                'INSERT INTO `form_vitals` SET `uuid` = ?, `pid` = ?, `questionnaire_response_id` = ?, ' . $set,
                [$uuid, $response->pid, $response->id, ...array_values($columns)]
            );
            $this->addForm($response, $id, self::VITALS_FORMDIR, 'Vitals');
            $this->mapVitalsForFhir($uuid);
        }

        return count($vitals);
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

    private static function int(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? intval($value) : null);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
