<?php

/**
 * A patient's flags: what each one is set to, setting and clearing them, and their history.
 *
 * Only active flags the current user may see (through each flag's access control object) are
 * listed or can be changed. An answer older than its flag's "days valid" has lapsed and counts as
 * unanswered. Every change is recorded in patient_flag_history and, once saved, announced with a
 * PatientFlagChangedEvent.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\PatientFlags;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Events\PatientFlags\PatientFlagChangedEvent;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class PatientFlagService
{
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly PatientFlagDefinitionService $definitions,
        private readonly FlagAccess $access,
        private readonly ClockInterface $clock,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly UuidRegistry $flagUuids = new UuidRegistry(['table_name' => PatientFlagDefinitionService::FLAG_TABLE]),
    ) {
    }

    /**
     * Every active flag the user may see, in display order, with the patient's answer to each.
     *
     * @return list<PatientFlagStatus>
     */
    public function flagsForPatient(PatientId $pid): array
    {
        $definitions = $this->visibleDefinitions();
        if ($definitions === []) {
            return [];
        }

        $rows = [];
        $records = QueryUtils::fetchRecordsNoLog(
            'SELECT f.`flag_definition_id`, f.`flag_option_id`, f.`note`, f.`updated_at`, f.`expires_at`,
                    u.`fname`, u.`lname`, u.`username`
               FROM `patient_flag` f
               LEFT JOIN `users` u ON u.`id` = f.`updated_by`
              WHERE f.`pid` = ?',
            [$pid->value]
        );
        foreach ($records as $row) {
            $rows[self::intOf($row, 'flag_definition_id')] = $row;
        }

        $now = $this->clock->now();
        $statuses = [];
        foreach ($definitions as $definition) {
            $row = $rows[$definition->id->value] ?? null;
            if ($row === null) {
                $statuses[] = new PatientFlagStatus($definition, null, null, '', '', null, null);
                continue;
            }

            $option = self::optionOf($definition, self::intOf($row, 'flag_option_id'));
            $expiresAt = $this->dateOf($row, 'expires_at');
            $lapsed = $expiresAt !== null && $expiresAt <= $now;
            $statuses[] = new PatientFlagStatus(
                definition: $definition,
                answer: $lapsed ? null : $option,
                lapsedAnswer: $lapsed ? $option : null,
                note: self::stringOf($row, 'note'),
                updatedBy: self::userName($row),
                updatedAt: $this->dateOf($row, 'updated_at'),
                expiresAt: $expiresAt,
            );
        }

        return $statuses;
    }

    /**
     * The flags whose current answer shows a badge near the patient name, in priority order.
     *
     * @return list<PatientFlagStatus>
     */
    public function headerBadges(PatientId $pid): array
    {
        return array_values(array_filter(
            $this->flagsForPatient($pid),
            static fn(PatientFlagStatus $status): bool => $status->showsHeaderBadge()
        ));
    }

    /**
     * Past changes to the flags the user may see, newest first, at most $limitPerFlag for each
     * flag so a flag changed often doesn't push another flag's history out.
     *
     * @return list<PatientFlagHistoryEntry>
     */
    public function historyForPatient(PatientId $pid, int $limitPerFlag = 50): array
    {
        $ids = array_map(static fn(FlagDefinition $definition): int => $definition->id->value, $this->visibleDefinitions());
        if ($ids === []) {
            return [];
        }

        $records = QueryUtils::fetchRecordsNoLog(
            'SELECT h.`flag_definition_id`, h.`note`, h.`changed_at`, h.`source`,
                    o1.`title` AS `old_title`, o2.`title` AS `new_title`,
                    u.`fname`, u.`lname`, u.`username`
               FROM (
                    SELECT `id`, `flag_definition_id`, `old_option_id`, `new_option_id`, `note`,
                           `changed_by`, `changed_at`, `source`,
                           ROW_NUMBER() OVER (
                               PARTITION BY `flag_definition_id` ORDER BY `changed_at` DESC, `id` DESC
                           ) AS `flag_row`
                      FROM `patient_flag_history`
                     WHERE `pid` = ? AND `flag_definition_id` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
                    ) h
               LEFT JOIN `patient_flag_option` o1 ON o1.`id` = h.`old_option_id`
               LEFT JOIN `patient_flag_option` o2 ON o2.`id` = h.`new_option_id`
               LEFT JOIN `users` u ON u.`id` = h.`changed_by`
              WHERE h.`flag_row` <= ?
              ORDER BY h.`changed_at` DESC, h.`id` DESC',
            [$pid->value, ...$ids, max(1, $limitPerFlag)]
        );

        $entries = [];
        foreach ($records as $row) {
            $entries[] = new PatientFlagHistoryEntry(
                definitionId: new FlagDefinitionId(self::intOf($row, 'flag_definition_id')),
                oldAnswer: self::nullableStringOf($row, 'old_title'),
                newAnswer: self::nullableStringOf($row, 'new_title'),
                note: self::stringOf($row, 'note'),
                changedBy: self::userName($row),
                changedAt: $this->dateOf($row, 'changed_at') ?? $this->clock->now(),
                source: FlagChangeSource::tryFrom(self::stringOf($row, 'source')),
            );
        }

        return $entries;
    }

    /**
     * Set a flag to an answer, or clear it, record the change in the flag's history, and once it
     * is committed send a PatientFlagChangedEvent.
     *
     * Setting the same answer again is recorded too: it confirms the answer and restarts its
     * "days valid". A retired answer can only be set again on a patient who already has it, so a
     * new reason can be saved without changing the answer.
     *
     * @throws PatientFlagRefusedException when the patient, flag or answer is not valid for this
     *         user, or a required reason is missing
     * @throws PatientFlagChangeNotAnnouncedException when the change was saved but a listener threw
     */
    public function setFlag(PatientFlagChange $change, UserId $userId): void
    {
        $definition = $this->visibleDefinition($change->definitionId);
        if (!$this->patientExists($change->pid)) {
            throw new PatientFlagRefusedException(PatientFlagRefusal::PatientNotFound);
        }
        if ($change->optionId !== null && !self::defines($definition, $change->optionId)) {
            throw new PatientFlagRefusedException(PatientFlagRefusal::AnswerNotOffered);
        }
        if ($definition->requiresReason && $change->note === '') {
            throw new PatientFlagRefusedException(PatientFlagRefusal::ReasonRequired);
        }

        $changed = QueryUtils::inTransaction(function () use ($change, $userId): ?PatientFlagChangedEvent {
            // Changes to one patient's flags take turns on the patient's row, so two first answers
            // to the same flag can't both insert (the second finds the first's row and updates it).
            // A merge locks the same row and a flag's deletion locks its definition, so a change
            // also waits for either to finish and then sees what it left.
            $patient = QueryUtils::fetchRecordsNoLog(
                'SELECT `pid` FROM `patient_data` WHERE `pid` = ? FOR UPDATE',
                [$change->pid->value]
            );
            if ($patient === []) {
                throw new PatientFlagRefusedException(PatientFlagRefusal::PatientNotFound);
            }
            // Check the flag's settings again as they are now: an administrator may have retired it,
            // restricted it, required a reason or changed its days valid while this change waited for
            // the patient's row. The lock makes a later edit of the flag wait for this change.
            $flag = QueryUtils::fetchRecordsNoLog(
                'SELECT `active`, `aco_spec`, `requires_reason`, `valid_for_days`
                   FROM `patient_flag_definition` WHERE `id` = ? LOCK IN SHARE MODE',
                [$change->definitionId->value]
            );
            if (
                $flag === []
                || self::intOf($flag[0], 'active') !== 1
                || !$this->access->canSee(self::stringOf($flag[0], 'aco_spec'))
            ) {
                throw new PatientFlagRefusedException(PatientFlagRefusal::FlagNotFound);
            }
            if (self::intOf($flag[0], 'requires_reason') === 1 && $change->note === '') {
                throw new PatientFlagRefusedException(PatientFlagRefusal::ReasonRequired);
            }
            $validForDays = self::nullableIntOf($flag[0], 'valid_for_days');
            // Read the answer as it is now, not as it was when the flag was loaded: one deleted since
            // is refused rather than left to the foreign key, and one retired since is seen as retired.
            // The lock makes a delete or retirement that starts later wait for this change, and the
            // code read here is the one the change event reports.
            $answerActive = null;
            $answerCode = null;
            if ($change->optionId !== null) {
                $answer = QueryUtils::fetchRecordsNoLog(
                    'SELECT `active`, `code` FROM `patient_flag_option` WHERE `id` = ? AND `flag_definition_id` = ? LOCK IN SHARE MODE',
                    [$change->optionId->value, $change->definitionId->value]
                );
                if ($answer === []) {
                    throw new PatientFlagRefusedException(PatientFlagRefusal::AnswerNotOffered);
                }
                $answerActive = self::intOf($answer[0], 'active') === 1;
                $answerCode = self::nullableStringOf($answer[0], 'code');
            }

            $current = QueryUtils::fetchRecordsNoLog(
                'SELECT `id`, `flag_option_id` FROM `patient_flag`
                  WHERE `pid` = ? AND `flag_definition_id` = ? FOR UPDATE',
                [$change->pid->value, $change->definitionId->value]
            );
            $currentId = $current === [] ? null : self::intOf($current[0], 'id');
            $oldOptionId = $current === [] ? null : self::intOf($current[0], 'flag_option_id');

            // A retired answer can only be kept, never newly chosen.
            if (
                $change->optionId !== null
                && $answerActive === false
                && $change->optionId->value !== $oldOptionId
            ) {
                throw new PatientFlagRefusedException(PatientFlagRefusal::AnswerNotOffered);
            }

            // Read the clock after the row lock, so a change that waited for another is dated after it.
            $now = $this->clock->now();
            $expires = ($change->optionId !== null && $validForDays !== null)
                ? $now->modify('+' . $validForDays . ' days')
                : null;
            $expiresAt = $expires?->format(self::DATETIME_FORMAT);
            $changedAt = $now->format(self::DATETIME_FORMAT);

            if ($change->optionId === null) {
                if ($currentId === null) {
                    // Already unanswered; nothing changed, so nothing to record or announce.
                    return null;
                }
                QueryUtils::sqlStatementThrowException('DELETE FROM `patient_flag` WHERE `id` = ?', [$currentId]);
            } elseif ($currentId === null) {
                QueryUtils::sqlInsert(
                    'INSERT INTO `patient_flag`
                        (`uuid`, `pid`, `flag_definition_id`, `flag_option_id`, `note`, `updated_by`, `updated_at`, `expires_at`)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $this->flagUuids->createUuid(),
                        $change->pid->value,
                        $change->definitionId->value,
                        $change->optionId->value,
                        $change->note,
                        $userId->value,
                        $changedAt,
                        $expiresAt,
                    ]
                );
            } else {
                QueryUtils::sqlStatementThrowException(
                    'UPDATE `patient_flag`
                        SET `flag_option_id` = ?, `note` = ?, `updated_by` = ?, `updated_at` = ?, `expires_at` = ?
                      WHERE `id` = ?',
                    [$change->optionId->value, $change->note, $userId->value, $changedAt, $expiresAt, $currentId]
                );
            }

            QueryUtils::sqlInsert(
                'INSERT INTO `patient_flag_history`
                    (`pid`, `flag_definition_id`, `old_option_id`, `new_option_id`, `note`, `changed_by`, `changed_at`, `source`, `source_id`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $change->pid->value,
                    $change->definitionId->value,
                    $oldOptionId,
                    $change->optionId?->value,
                    $change->note,
                    $userId->value,
                    $changedAt,
                    $change->source->value,
                    $change->sourceId,
                ]
            );

            return new PatientFlagChangedEvent(
                pid: $change->pid,
                definitionId: $change->definitionId,
                oldOptionId: $oldOptionId === null ? null : new FlagOptionId($oldOptionId),
                newOptionId: $change->optionId,
                newOptionCode: $answerCode,
                userId: $userId,
                source: $change->source,
                sourceId: $change->sourceId,
                changedAt: $now,
                expiresAt: $expires,
            );
        });

        // Only after the commit, so a change that was rolled back is never announced.
        if ($changed === null) {
            return;
        }
        try {
            $this->dispatcher->dispatch($changed, PatientFlagChangedEvent::EVENT_NAME);
        } catch (\Throwable $e) {
            // The change is committed; a listener's failure must not make it look unsaved.
            throw new PatientFlagChangeNotAnnouncedException($changed, $e);
        }
    }

    /**
     * Active definitions the user may see, in display order.
     *
     * @return list<FlagDefinition>
     */
    private function visibleDefinitions(): array
    {
        return array_values(array_filter(
            $this->definitions->listDefinitions(),
            fn(FlagDefinition $definition): bool => $definition->active && $this->access->canSee($definition->acoSpec)
        ));
    }

    /**
     * @throws PatientFlagRefusedException when the flag is missing, retired or hidden from this user
     */
    private function visibleDefinition(FlagDefinitionId $id): FlagDefinition
    {
        foreach ($this->visibleDefinitions() as $definition) {
            if ($definition->id->value === $id->value) {
                return $definition;
            }
        }

        throw new PatientFlagRefusedException(PatientFlagRefusal::FlagNotFound);
    }

    private function patientExists(PatientId $pid): bool
    {
        return QueryUtils::fetchRecordsNoLog('SELECT 1 FROM `patient_data` WHERE `pid` = ?', [$pid->value]) !== [];
    }

    /**
     * Whether the answer belongs to this flag, retired or not.
     */
    private static function defines(FlagDefinition $definition, FlagOptionId $optionId): bool
    {
        return self::optionOf($definition, $optionId->value) !== null;
    }

    /**
     * The answer with this id, retired answers included, so a patient keeps showing an answer
     * that was retired after it was set.
     */
    private static function optionOf(FlagDefinition $definition, int $optionId): ?FlagOption
    {
        foreach ($definition->options as $option) {
            if ($option->id->value === $optionId) {
                return $option;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $row
     */
    private function dateOf(array $row, string $key): ?\DateTimeImmutable
    {
        $value = $row[$key] ?? null;
        if (!is_string($value) || $value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat(self::DATETIME_FORMAT, $value, $this->clock->now()->getTimezone());

        return $date === false ? null : $date;
    }

    /**
     * @param array<mixed> $row
     */
    private static function userName(array $row): string
    {
        $name = trim(self::stringOf($row, 'fname') . ' ' . self::stringOf($row, 'lname'));

        return $name !== '' ? $name : self::stringOf($row, 'username');
    }

    /**
     * @param array<mixed> $row
     */
    private static function intOf(array $row, string $key): int
    {
        $value = filter_var($row[$key] ?? null, FILTER_VALIDATE_INT);

        return $value === false ? 0 : $value;
    }

    /**
     * @param array<mixed> $row
     */
    private static function stringOf(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * @param array<mixed> $row
     */
    private static function nullableIntOf(array $row, string $key): ?int
    {
        $value = filter_var($row[$key] ?? null, FILTER_VALIDATE_INT);

        return $value === false ? null : $value;
    }

    /**
     * @param array<mixed> $row
     */
    private static function nullableStringOf(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
