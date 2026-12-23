<?php

/**
 * Records the observations a stored QuestionnaireResponse's Questionnaire asks for.
 *
 * Callers call it once answers are accepted into the chart: a staff member saves a questionnaire,
 * charts or audits a portal questionnaire, or approves a patient app response. A completed
 * response records final observations, an amended one amended observations, and one entered in
 * error marks what it recorded entered in error. A response in any other status (held, draft,
 * in-progress, stopped) records nothing; one that recorded before, and was then reopened, has
 * what it recorded marked entered in error, so its old answers don't stay current in the chart.
 * Recording again is safe and updates what was recorded.
 *
 * It starts no transaction. The save paths (the encounter form, the dashboard, a FHIR write)
 * commit the answers first and record in a transaction of their own, which a failure rolls back
 * alone: the answers stay saved, the failure reaches the user as an error, and saving the
 * answers again records them. An approval records in the approval's transaction, so a failure
 * undoes the approval.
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
use OpenEMR\Common\Logging\EventAuditLogger;

final readonly class QuestionnaireObservationExtraction
{
    private const STATUSES = ['completed' => 'final', 'amended' => 'amended', 'entered-in-error' => 'entered-in-error'];

    public function __construct(
        private ObservationExtractionWriter $writer = new ObservationExtractionWriter(),
    ) {
    }

    /**
     * @param int $responseId questionnaire_response.id
     * @param string $recordedBy the username of the staff member who accepted the answers
     * @return int how many observations and vital signs are recorded for the response
     */
    public function record(int $responseId, int $pid, string $recordedBy): int
    {
        return $this->recordWith($responseId, $pid, $recordedBy, false);
    }

    /**
     * Takes back what was recorded from the response, whatever its status, because the
     * questionnaire form holding it was deleted: its observations are marked entered in error
     * and made inactive, and its Observations and Vitals forms are marked deleted.
     */
    public function retract(int $responseId, int $pid, string $recordedBy): void
    {
        $this->recordWith($responseId, $pid, $recordedBy, true);
    }

    /**
     * Marks the Questionnaire Assessments form with this forms.id deleted and, in the same
     * transaction, takes back what its response recorded. A form with no response, or a response
     * that recorded nothing, is only marked deleted. Starts its own transaction, so it must not be
     * called inside another.
     *
     * @return bool false when the forms.id is not a Questionnaire Assessments form, which is left
     *     for the caller's ordinary delete
     */
    public function deleteQuestionnaireForm(int $formsId, string $deletedBy): bool
    {
        // The forms row's assessment and patient never change, so they are read before the
        // transaction. Inside it, only locking reads run until the response is locked: under
        // REPEATABLE READ a plain read would fix the snapshot early, and the writer's unlocked
        // reads could then miss rows a recording committed while the delete waited for the lock.
        $form = QueryUtils::querySingleRow(
            "SELECT `form_id`, `pid` FROM `forms` WHERE `id` = ? AND `formdir` = 'questionnaire_assessments'",
            [$formsId]
        );
        $assessmentId = is_array($form) ? self::int($form['form_id'] ?? null) : null;
        $pid = is_array($form) ? self::int($form['pid'] ?? null) : null;
        if ($assessmentId === null || $pid === null) {
            return false;
        }
        QueryUtils::inTransaction(function () use ($formsId, $deletedBy, $assessmentId, $pid): void {
            $responseId = $this->lockAssessmentResponse($assessmentId, $pid);
            $id = $responseId === null ? null : $this->idOf($responseId, $pid);
            if ($id !== null) {
                $this->retract($id, $pid, $deletedBy);
            }
            QueryUtils::sqlStatementThrowException(
                "UPDATE `forms` SET `deleted` = 1 WHERE `id` = ? AND `formdir` = 'questionnaire_assessments'",
                [$formsId]
            );
        });

        return true;
    }

    /**
     * Locks the response a Questionnaire Assessments form shows, for a delete or a filing of the
     * form, and returns its response_id; null when the form shows none. Called inside the
     * caller's transaction, before it locks the form's forms row.
     *
     * The assessment row is read under a shared lock first. A save that gives the form its first
     * response writes that row, so either it commits first and its response is found here, or it
     * waits until this transaction ends; its recording then sees the outcome. The response is
     * locked next and the forms row last, the order a recording takes its locks in (response, then
     * the forms rows it checks), so a delete, a filing and a recording never deadlock one another.
     *
     * @param int $assessmentId form_questionnaire_assessments.id
     */
    public function lockAssessmentResponse(int $assessmentId, int $pid): ?string
    {
        $responseId = self::text(QueryUtils::fetchSingleValue(
            'SELECT `response_id` FROM `form_questionnaire_assessments` WHERE `id` = ? AND `pid` = ? LOCK IN SHARE MODE',
            'response_id',
            [$assessmentId, $pid]
        ));
        if ($responseId === '') {
            return null;
        }
        $this->idOf($responseId, $pid);

        return $responseId;
    }

    private function recordWith(int $responseId, int $pid, string $recordedBy, bool $retracting): int
    {
        // Locked until the caller's transaction ends, so the answers and encounter recorded are
        // the latest: a save or filing of the same response waits rather than interleaving. This
        // lock is the only one recording needs; the writer reads the response's rows unlocked.
        $row = QueryUtils::querySingleRow(
            'SELECT `id`, `response_id`, `encounter`, `status`, `questionnaire`, `questionnaire_response`,'
            . ' `questionnaire_foreign_id`, `questionnaire_id`, `questionnaire_name`, `create_time`, `creator_user_id`'
            . ' FROM `questionnaire_response` WHERE `id` = ? AND `patient_id` = ? FOR UPDATE',
            [$responseId, $pid]
        );
        if (!is_array($row)) {
            return 0;
        }
        // A save that commits its answers and then records them can lose a race with a delete of
        // its questionnaire form in between: the delete found nothing to take back. Read under
        // the response's lock (a delete takes it before marking the form deleted), a deleted form
        // takes back whatever was recorded instead of recording again.
        $retracting = $retracting || $this->formIsDeleted(self::text($row['response_id'] ?? null), $pid);
        $status = $retracting
            ? 'entered-in-error'
            : self::STATUSES[strtolower(self::text($row['status'] ?? null))] ?? null;
        if ($status === null) {
            // Reopened after it recorded: what the old answers recorded is taken back.
            if (!$this->recordedAnything($responseId, $pid)) {
                return 0;
            }
            $status = 'entered-in-error';
        }
        // Turned off in Questionnaire Availability: off stops new recordings. A response whose
        // recording is still in the chart keeps that recording up to date, so no value goes stale
        // and none leaves the chart because of the switch, but adds nothing to it; a delete or
        // reopen still takes it back. One whose recording was taken back has nothing live, so it
        // does not record again.
        $updateOnly = false;
        if ($status !== 'entered-in-error' && !$this->recordsObservations($row)) {
            if (!$this->hasLiveRecording($responseId, $pid)) {
                return 0;
            }
            $updateOnly = true;
        }
        $answers = self::json($row['questionnaire_response'] ?? null);
        $observations = $status === 'entered-in-error'
            ? []
            : ObservationExtractor::extract($this->questionnaire($row), $answers, ServiceContainer::getLogger());
        $creator = self::int($row['creator_user_id'] ?? null);
        $answeredBy = $creator === null ? '' : self::text(QueryUtils::fetchSingleValue(
            'SELECT `username` FROM `users` WHERE `id` = ?',
            'username',
            [$creator]
        ));
        $name = self::text($row['questionnaire_name'] ?? null);
        $response = new RecordedResponse(
            id: $responseId,
            pid: $pid,
            encounter: self::int($row['encounter'] ?? null) ?? 0,
            questionnaireName: $name !== '' ? $name : 'Questionnaire',
            authored: self::authored($answers, self::text($row['create_time'] ?? null)),
            status: $status,
            answeredBy: $answeredBy !== '' ? $answeredBy : null,
            recordedBy: $recordedBy,
        );
        $count = $this->writer->write($response, $observations, $updateOnly);
        if ($count > 0 || ($status === 'entered-in-error' && $this->recordedAnything($responseId, $pid))) {
            EventAuditLogger::getInstance()->newEvent(
                'questionnaire-observations',
                $recordedBy,
                '',
                1,
                ($status === 'entered-in-error' ? 'Marked entered in error the observations from' : 'Recorded ' . $count . ' observations from')
                . ' QuestionnaireResponse ' . self::text($row['response_id'] ?? null),
                $pid
            );
        }

        return $count;
    }

    /**
     * The same, for the response with this response_id (its uuid as text).
     */
    public function recordByResponseId(string $responseId, int $pid, string $recordedBy): int
    {
        $id = $this->idOf($responseId, $pid);

        return $id === null ? 0 : $this->record($id, $pid, $recordedBy);
    }

    /**
     * Moves what was recorded from the response with this response_id into the encounter.
     */
    public function moveToEncounter(string $responseId, int $pid, int $encounter): void
    {
        $id = $this->idOf($responseId, $pid);
        if ($id !== null) {
            $this->writer->moveToEncounter($id, $pid, $encounter);
        }
    }

    /**
     * Whether anything was ever recorded from the response, so taking it back is worth an audit
     * event.
     */
    private function recordedAnything(int $responseId, int $pid): bool
    {
        return QueryUtils::fetchSingleValue(
            'SELECT `id` FROM `form_observation` WHERE `questionnaire_response_id` = ? AND `pid` = ? AND `questionnaire_item_link_id` IS NOT NULL'
            . ' UNION ALL SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ? AND `pid` = ? LIMIT 1',
            'id',
            [$responseId, $pid, $responseId, $pid]
        ) !== null;
    }

    /**
     * Whether the response has a recording still in the chart: an active observation recorded
     * from its answers that is not entered in error, or active vitals. What a reopen or a delete
     * took back does not count.
     */
    private function hasLiveRecording(int $responseId, int $pid): bool
    {
        return QueryUtils::fetchSingleValue(
            'SELECT `id` FROM `form_observation` WHERE `questionnaire_response_id` = ? AND `pid` = ?'
            . " AND `questionnaire_item_link_id` IS NOT NULL AND `activity` = 1 AND `ob_status` <> 'entered-in-error'"
            . ' UNION ALL SELECT `id` FROM `form_vitals` WHERE `questionnaire_response_id` = ? AND `pid` = ? AND `activity` = 1 LIMIT 1',
            'id',
            [$responseId, $pid, $responseId, $pid]
        ) !== null;
    }

    /**
     * Whether the response is held by Questionnaire Assessments forms that are all deleted. A
     * response with no such form (a dashboard save, a FHIR write) is not.
     */
    private function formIsDeleted(string $responseId, int $pid): bool
    {
        if ($responseId === '') {
            return false;
        }
        // A locking read, so a delete committed while this waited for the response is seen.
        $flags = QueryUtils::fetchTableColumn(
            'SELECT f.`deleted` FROM `form_questionnaire_assessments` AS q'
            . " JOIN `forms` AS f ON f.`form_id` = q.`id` AND f.`formdir` = 'questionnaire_assessments' AND f.`pid` = q.`pid`"
            . ' WHERE q.`response_id` = ? AND q.`pid` = ? LOCK IN SHARE MODE',
            'deleted',
            [$responseId, $pid]
        );

        return $flags !== [] && array_filter($flags, fn(mixed $deleted): bool => !is_numeric($deleted) || (int) $deleted !== 1) === [];
    }

    /**
     * The response's id. A locking read, like record()'s: it is the first statement a FHIR or
     * approval recording runs on the response, and a plain read here would fix the transaction's
     * view before the lock is held, hiding the rows a recording that held the lock first wrote.
     */
    private function idOf(string $responseId, int $pid): ?int
    {
        return self::int(QueryUtils::fetchSingleValue(
            'SELECT `id` FROM `questionnaire_response` WHERE `response_id` = ? AND `patient_id` = ? FOR UPDATE',
            'id',
            [$responseId, $pid]
        ));
    }

    /**
     * Whether the response's questionnaire may record observations: false only when its
     * repository questionnaire is turned off in Questionnaire Availability. A response linked to
     * an active row follows that row's setting. Otherwise (no link, a link to a row since
     * deleted, or a link to an inactive row) every active row with the same questionnaire id
     * must allow it, since the grid shows a box for each. With no active row, a response linked
     * to an inactive one keeps that row's setting, and any other response records.
     *
     * @param array<array-key, mixed> $row
     */
    private function recordsObservations(array $row): bool
    {
        $foreignId = self::int($row['questionnaire_foreign_id'] ?? null);
        $questionnaireId = self::text($row['questionnaire_id'] ?? null);
        $linked = $foreignId === null ? null : QueryUtils::querySingleRow(
            'SELECT `record_observations`, `active`, `questionnaire_id` FROM `questionnaire_repository` WHERE `id` = ?',
            [$foreignId]
        );
        if (is_array($linked) && self::int($linked['active'] ?? null) === 1) {
            return self::recording($linked['record_observations'] ?? null);
        }
        // No link, a link to a row since deleted, or a link to an inactive row: the active rows
        // with the questionnaire id, the only kind whose setting the availability grid shows
        // and changes. The grid has a box for each, so it records only if every one allows it.
        if (is_array($linked) && self::text($linked['questionnaire_id'] ?? null) !== '') {
            $questionnaireId = self::text($linked['questionnaire_id'] ?? null);
        }
        if ($questionnaireId !== '') {
            $active = QueryUtils::fetchSingleValue(
                'SELECT MIN(`record_observations`) AS `record_observations` FROM `questionnaire_repository`'
                . ' WHERE `questionnaire_id` = ? AND `active` = 1',
                'record_observations',
                [$questionnaireId]
            );
            if ($active !== null) {
                return self::recording($active);
            }
        }

        // No active row for it: a linked inactive questionnaire keeps the setting it had when it
        // was made inactive; anything else records.
        return is_array($linked) ? self::recording($linked['record_observations'] ?? null) : true;
    }

    private static function recording(mixed $record): bool
    {
        return !is_numeric($record) || (int) $record !== 0;
    }

    /**
     * The Questionnaire stored with the response, or else the one in the repository.
     *
     * @param array<array-key, mixed> $row
     * @return array<array-key, mixed>
     */
    private function questionnaire(array $row): array
    {
        $stored = self::json($row['questionnaire'] ?? null);
        if (isset($stored['item'])) {
            return $stored;
        }
        $foreignId = self::int($row['questionnaire_foreign_id'] ?? null);
        if ($foreignId === null) {
            return $stored;
        }

        return self::json(QueryUtils::fetchSingleValue(
            'SELECT `questionnaire` FROM `questionnaire_repository` WHERE `id` = ?',
            'questionnaire',
            [$foreignId]
        ));
    }

    /**
     * When the response was answered, Y-m-d H:i:s: its authored time in server time, or else
     * when it was stored.
     *
     * @param array<array-key, mixed> $answers
     */
    private static function authored(array $answers, string $stored): string
    {
        $authored = self::text($answers['authored'] ?? null);
        if ($authored !== '') {
            try {
                return (new \DateTimeImmutable($authored))
                    ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                    ->format('Y-m-d H:i:s');
            } catch (\DateMalformedStringException) {
                // not a date; fall back to when it was stored
            }
        }

        return $stored !== '' ? $stored : date('Y-m-d H:i:s');
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function json(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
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
