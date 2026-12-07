<?php

/**
 * Patient flag definitions and their answers: the flags a practice sets up, such as Controlled
 * substance (Yes / No) or Flu Vaccine (Yes / No / Unknown).
 *
 * A definition or answer that any patient has used, now or in the past, is retired instead of
 * deleted, so a patient's flag and its history keep pointing at something real.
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

class PatientFlagDefinitionService
{
    public const DEFINITION_TABLE = 'patient_flag_definition';
    public const OPTION_TABLE = 'patient_flag_option';
    public const FLAG_TABLE = 'patient_flag';
    public const HISTORY_TABLE = 'patient_flag_history';

    /** Gap left between answers added without a position, so one can be slotted in between. */
    private const SEQ_STEP = 10;

    public function __construct(
        private readonly UuidRegistry $definitionUuids = new UuidRegistry(['table_name' => self::DEFINITION_TABLE]),
    ) {
    }

    /**
     * Every definition, retired ones included, in display order.
     *
     * @return list<FlagDefinition>
     */
    public function listDefinitions(): array
    {
        $rows = QueryUtils::fetchRecordsNoLog(
            'SELECT * FROM `patient_flag_definition` ORDER BY `active` DESC, `seq`, `title`, `id`',
            []
        );
        $options = $this->optionsByDefinition();

        $definitions = [];
        foreach ($rows as $row) {
            $id = self::intOf($row, 'id');
            $definitions[] = self::definitionFromRow($row, $options[$id] ?? []);
        }

        return $definitions;
    }

    public function findDefinition(FlagDefinitionId $id): ?FlagDefinition
    {
        $rows = QueryUtils::fetchRecordsNoLog(
            'SELECT * FROM `patient_flag_definition` WHERE `id` = ?',
            [$id->value]
        );
        if ($rows === []) {
            return null;
        }

        return self::definitionFromRow($rows[0], $this->optionsByDefinition($id)[$id->value] ?? []);
    }

    /**
     * Create a definition, with its first answers if any are given.
     *
     * @param list<FlagOptionDraft> $options
     * @throws FlagChangeRefusedException when the code is already used by another flag
     */
    public function createDefinition(FlagDefinitionDraft $draft, array $options = []): FlagDefinitionId
    {
        $this->assertCodeFree($draft, null);

        return QueryUtils::inTransaction(function () use ($draft, $options): FlagDefinitionId {
            $id = new FlagDefinitionId(QueryUtils::sqlInsert(
                'INSERT INTO `patient_flag_definition`
                    (`uuid`, `title`, `description`, `abbreviation`, `code_system`, `code`, `aco_spec`,
                     `requires_reason`, `valid_for_days`, `show_in_header`, `seq`, `active`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)',
                [
                    $this->definitionUuids->createUuid(),
                    ...self::definitionBinds($draft),
                ]
            ));
            foreach ($options as $option) {
                $this->insertOption($id, $option);
            }

            return $id;
        });
    }

    /**
     * @throws FlagChangeRefusedException when the definition is gone or the code is taken
     */
    public function updateDefinition(FlagDefinitionId $id, FlagDefinitionDraft $draft): void
    {
        $this->assertDefinitionExists($id);
        $this->assertCodeFree($draft, $id);

        QueryUtils::sqlStatementThrowException(
            'UPDATE `patient_flag_definition`
                SET `title` = ?, `description` = ?, `abbreviation` = ?, `code_system` = ?, `code` = ?,
                    `aco_spec` = ?, `requires_reason` = ?, `valid_for_days` = ?, `show_in_header` = ?,
                    `seq` = ?
              WHERE `id` = ?',
            [...self::definitionBinds($draft), $id->value]
        );
    }

    /**
     * Retire a definition (it stops being offered or shown) or bring it back.
     *
     * @throws FlagChangeRefusedException when the definition is gone
     */
    public function setDefinitionActive(FlagDefinitionId $id, bool $active): void
    {
        $this->assertDefinitionExists($id);
        QueryUtils::sqlStatementThrowException(
            'UPDATE `patient_flag_definition` SET `active` = ? WHERE `id` = ?',
            [$active ? 1 : 0, $id->value]
        );
    }

    /**
     * Delete a definition and its answers. Only allowed while no patient has ever had the flag.
     *
     * @throws FlagChangeRefusedException when the definition is gone or has been used
     */
    public function deleteDefinition(FlagDefinitionId $id): void
    {
        QueryUtils::inTransaction(function () use ($id): void {
            // Saving a patient's flag or adding an answer has to share-lock this row first, so
            // once it is locked here nothing can start using the flag before it is gone.
            self::lockDefinition($id, 'FOR UPDATE');
            if ($this->isDefinitionInUse($id)) {
                throw new FlagChangeRefusedException(FlagChangeRefusal::DefinitionInUse);
            }
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `patient_flag_option` WHERE `flag_definition_id` = ?',
                [$id->value]
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM `patient_flag_definition` WHERE `id` = ?',
                [$id->value]
            );
        });
    }

    /**
     * Whether any patient has the flag now or had it in the past.
     */
    public function isDefinitionInUse(FlagDefinitionId $id): bool
    {
        return self::countOf(
            'SELECT (EXISTS (SELECT 1 FROM `patient_flag` WHERE `flag_definition_id` = ?)
                  OR EXISTS (SELECT 1 FROM `patient_flag_history` WHERE `flag_definition_id` = ?)) AS `n`',
            [$id->value, $id->value]
        ) > 0;
    }

    /**
     * How many patients currently have an answer to each flag, expired answers included.
     *
     * @return array<int, int> definition id => patient count; flags nobody has are left out
     */
    public function patientCountsByDefinition(): array
    {
        $counts = [];
        $rows = QueryUtils::fetchRecordsNoLog(
            'SELECT `flag_definition_id`, COUNT(*) AS `patients` FROM `patient_flag` GROUP BY `flag_definition_id`',
            []
        );
        foreach ($rows as $row) {
            $counts[self::intOf($row, 'flag_definition_id')] = self::intOf($row, 'patients');
        }

        return $counts;
    }

    /**
     * @throws FlagChangeRefusedException when the definition is gone or the code is taken
     */
    public function addOption(FlagDefinitionId $definitionId, FlagOptionDraft $draft): FlagOptionId
    {
        $this->assertDefinitionExists($definitionId);
        $this->assertOptionCodeFree($definitionId, $draft, null);

        return QueryUtils::inTransaction(function () use ($definitionId, $draft): FlagOptionId {
            // Waits out a delete of the flag that has started, then finds the flag gone.
            self::lockDefinition($definitionId, 'LOCK IN SHARE MODE');

            return $this->insertOption($definitionId, $draft);
        });
    }

    /**
     * @throws FlagChangeRefusedException when the answer is gone or the code is taken
     */
    public function updateOption(FlagOptionId $id, FlagOptionDraft $draft): void
    {
        $definitionId = $this->definitionIdOfOption($id);
        $this->assertOptionCodeFree($definitionId, $draft, $id);

        QueryUtils::inTransaction(static function () use ($id, $definitionId, $draft): void {
            // A retired answer is never preselected, so it keeps is_default = 0 and leaves the
            // flag's current preselected answer alone.
            QueryUtils::sqlStatementThrowException(
                'UPDATE `patient_flag_option`
                    SET `title` = ?, `seq` = COALESCE(?, `seq`), `is_default` = IF(`active` = 1, ?, 0), `shows_badge` = ?,
                        `badge_style` = ?, `action_text` = ?, `code` = ?
                  WHERE `id` = ?',
                [...self::optionBinds($draft), $id->value]
            );
            $isActive = self::countOf(
                'SELECT COUNT(*) AS `n` FROM `patient_flag_option` WHERE `id` = ? AND `active` = 1',
                [$id->value]
            ) > 0;
            if ($draft->isDefault && $isActive) {
                self::clearOtherDefaults($definitionId, $id);
            }
        });
    }

    /**
     * Retire an answer (staff can no longer pick it) or bring it back.
     *
     * @throws FlagChangeRefusedException when the answer is gone
     */
    public function setOptionActive(FlagOptionId $id, bool $active): void
    {
        $this->definitionIdOfOption($id);
        QueryUtils::sqlStatementThrowException(
            'UPDATE `patient_flag_option` SET `active` = ?, `is_default` = IF(?, `is_default`, 0) WHERE `id` = ?',
            [$active ? 1 : 0, $active ? 1 : 0, $id->value]
        );
    }

    /**
     * Delete an answer. Only allowed while no patient has ever had it.
     *
     * @throws FlagChangeRefusedException when the answer is gone or has been used
     */
    public function deleteOption(FlagOptionId $id): void
    {
        QueryUtils::inTransaction(function () use ($id): void {
            // A patient's flag can only be saved with this answer once the lock is released (the
            // foreign key check waits for it), so the use check below can't go stale.
            $locked = QueryUtils::fetchRecordsNoLog(
                'SELECT `id` FROM `patient_flag_option` WHERE `id` = ? FOR UPDATE',
                [$id->value]
            );
            if ($locked === []) {
                throw new FlagChangeRefusedException(FlagChangeRefusal::OptionNotFound);
            }
            if ($this->isOptionInUse($id)) {
                throw new FlagChangeRefusedException(FlagChangeRefusal::OptionInUse);
            }
            QueryUtils::sqlStatementThrowException('DELETE FROM `patient_flag_option` WHERE `id` = ?', [$id->value]);
        });
    }

    /**
     * Whether any patient has the answer now or had it in the past.
     */
    public function isOptionInUse(FlagOptionId $id): bool
    {
        return self::countOf(
            'SELECT (EXISTS (SELECT 1 FROM `patient_flag` WHERE `flag_option_id` = ?)
                  OR EXISTS (SELECT 1 FROM `patient_flag_history` WHERE `old_option_id` = ? OR `new_option_id` = ?)) AS `n`',
            [$id->value, $id->value, $id->value]
        ) > 0;
    }

    private function insertOption(FlagDefinitionId $definitionId, FlagOptionDraft $draft): FlagOptionId
    {
        $seq = $draft->seq ?? self::countOf(
            'SELECT COALESCE(MAX(`seq`), 0) AS `n` FROM `patient_flag_option` WHERE `flag_definition_id` = ?',
            [$definitionId->value]
        ) + self::SEQ_STEP;

        $id = new FlagOptionId(QueryUtils::sqlInsert(
            'INSERT INTO `patient_flag_option`
                (`flag_definition_id`, `title`, `seq`, `is_default`, `shows_badge`, `badge_style`, `action_text`, `code`, `active`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)',
            [
                $definitionId->value,
                $draft->title,
                $seq,
                $draft->isDefault ? 1 : 0,
                $draft->showsBadge ? 1 : 0,
                $draft->badgeStyle->value ?? '',
                $draft->actionText,
                $draft->code,
            ]
        ));
        if ($draft->isDefault) {
            self::clearOtherDefaults($definitionId, $id);
        }

        return $id;
    }

    /**
     * At most one answer per flag is preselected: choosing one unsets the rest.
     */
    private static function clearOtherDefaults(FlagDefinitionId $definitionId, FlagOptionId $keep): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE `patient_flag_option` SET `is_default` = 0 WHERE `flag_definition_id` = ? AND `id` <> ?',
            [$definitionId->value, $keep->value]
        );
    }

    /**
     * @throws FlagChangeRefusedException when the definition is gone
     */
    private function assertDefinitionExists(FlagDefinitionId $id): void
    {
        if (self::countOf('SELECT COUNT(*) AS `n` FROM `patient_flag_definition` WHERE `id` = ?', [$id->value]) === 0) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::DefinitionNotFound);
        }
    }

    /**
     * Lock a definition's row for the rest of the transaction.
     *
     * @param 'FOR UPDATE'|'LOCK IN SHARE MODE' $mode
     * @throws FlagChangeRefusedException when the definition is gone
     */
    private static function lockDefinition(FlagDefinitionId $id, string $mode): void
    {
        $locked = QueryUtils::fetchRecordsNoLog(
            'SELECT `id` FROM `patient_flag_definition` WHERE `id` = ? ' . $mode,
            [$id->value]
        );
        if ($locked === []) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::DefinitionNotFound);
        }
    }

    /**
     * @throws FlagChangeRefusedException when the answer is gone
     */
    private function definitionIdOfOption(FlagOptionId $id): FlagDefinitionId
    {
        $rows = QueryUtils::fetchRecordsNoLog(
            'SELECT `flag_definition_id` FROM `patient_flag_option` WHERE `id` = ?',
            [$id->value]
        );
        if ($rows === []) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::OptionNotFound);
        }

        return new FlagDefinitionId(self::intOf($rows[0], 'flag_definition_id'));
    }

    /**
     * Two flags may not share a code, or questionnaires and rules couldn't tell them apart.
     *
     * @throws FlagChangeRefusedException
     */
    private function assertCodeFree(FlagDefinitionDraft $draft, ?FlagDefinitionId $self): void
    {
        if ($draft->codeSystem === null || $draft->code === null) {
            return;
        }
        $taken = self::countOf(
            'SELECT COUNT(*) AS `n` FROM `patient_flag_definition` WHERE `code_system` = ? AND `code` = ? AND `id` <> ?',
            [$draft->codeSystem, $draft->code, $self->value ?? 0]
        );
        if ($taken > 0) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::CodeInUse);
        }
    }

    /**
     * Two answers of one flag may not share a code.
     *
     * @throws FlagChangeRefusedException
     */
    private function assertOptionCodeFree(FlagDefinitionId $definitionId, FlagOptionDraft $draft, ?FlagOptionId $self): void
    {
        if ($draft->code === null) {
            return;
        }
        $taken = self::countOf(
            'SELECT COUNT(*) AS `n` FROM `patient_flag_option` WHERE `flag_definition_id` = ? AND `code` = ? AND `id` <> ?',
            [$definitionId->value, $draft->code, $self->value ?? 0]
        );
        if ($taken > 0) {
            throw new FlagChangeRefusedException(FlagChangeRefusal::OptionCodeInUse);
        }
    }

    /**
     * @return array<int, list<FlagOption>> definition id => its answers in order
     */
    private function optionsByDefinition(?FlagDefinitionId $only = null): array
    {
        $sql = 'SELECT * FROM `patient_flag_option`';
        $binds = [];
        if ($only !== null) {
            $sql .= ' WHERE `flag_definition_id` = ?';
            $binds[] = $only->value;
        }
        $sql .= ' ORDER BY `flag_definition_id`, `seq`, `id`';

        $byDefinition = [];
        foreach (QueryUtils::fetchRecordsNoLog($sql, $binds) as $row) {
            $option = self::optionFromRow($row);
            $byDefinition[$option->definitionId->value][] = $option;
        }

        return $byDefinition;
    }

    /**
     * @return list<string|int|null> values for the definition columns, in the order the INSERT and UPDATE name them
     */
    private static function definitionBinds(FlagDefinitionDraft $draft): array
    {
        return [
            $draft->title,
            $draft->description,
            $draft->abbreviation,
            $draft->codeSystem,
            $draft->code,
            $draft->acoSpec,
            $draft->requiresReason ? 1 : 0,
            $draft->validForDays,
            $draft->showInHeader ? 1 : 0,
            $draft->seq,
        ];
    }

    /**
     * @return list<string|int|null> values for the option columns, in the order the UPDATE names them
     */
    private static function optionBinds(FlagOptionDraft $draft): array
    {
        return [
            $draft->title,
            $draft->seq,
            $draft->isDefault ? 1 : 0,
            $draft->showsBadge ? 1 : 0,
            $draft->badgeStyle->value ?? '',
            $draft->actionText,
            $draft->code,
        ];
    }

    /**
     * @param array<mixed> $row
     * @param list<FlagOption> $options
     */
    private static function definitionFromRow(array $row, array $options): FlagDefinition
    {
        $uuid = $row['uuid'] ?? null;

        return new FlagDefinition(
            id: new FlagDefinitionId(self::intOf($row, 'id')),
            uuid: is_string($uuid) && $uuid !== '' ? UuidRegistry::uuidToString($uuid) : null,
            title: self::stringOf($row, 'title'),
            description: self::stringOf($row, 'description'),
            abbreviation: self::stringOf($row, 'abbreviation'),
            codeSystem: self::nullableStringOf($row, 'code_system'),
            code: self::nullableStringOf($row, 'code'),
            acoSpec: self::stringOf($row, 'aco_spec'),
            requiresReason: self::intOf($row, 'requires_reason') === 1,
            validForDays: self::nullableIntOf($row, 'valid_for_days'),
            showInHeader: self::intOf($row, 'show_in_header') === 1,
            seq: self::intOf($row, 'seq'),
            active: self::intOf($row, 'active') === 1,
            options: $options,
        );
    }

    /**
     * @param array<mixed> $row
     */
    private static function optionFromRow(array $row): FlagOption
    {
        return new FlagOption(
            id: new FlagOptionId(self::intOf($row, 'id')),
            definitionId: new FlagDefinitionId(self::intOf($row, 'flag_definition_id')),
            title: self::stringOf($row, 'title'),
            seq: self::intOf($row, 'seq'),
            isDefault: self::intOf($row, 'is_default') === 1,
            showsBadge: self::intOf($row, 'shows_badge') === 1,
            badgeStyle: BadgeStyle::tryFrom(self::stringOf($row, 'badge_style')),
            actionText: self::stringOf($row, 'action_text'),
            code: self::nullableStringOf($row, 'code'),
            active: self::intOf($row, 'active') === 1,
        );
    }

    /**
     * Run a query whose one row has a single integer column named n.
     *
     * @param list<string|int|null> $binds
     */
    private static function countOf(string $sql, array $binds): int
    {
        $rows = QueryUtils::fetchRecordsNoLog($sql, $binds);

        return $rows === [] ? 0 : self::intOf($rows[0], 'n');
    }

    /**
     * @param array<mixed> $row
     */
    private static function intOf(array $row, string $column): int
    {
        $value = self::nullableIntOf($row, $column);
        if ($value === null) {
            throw new \UnexpectedValueException("Patient flag column {$column} is not an integer");
        }

        return $value;
    }

    /**
     * @param array<mixed> $row
     */
    private static function nullableIntOf(array $row, string $column): ?int
    {
        $value = $row[$column] ?? null;
        if ($value === null || is_int($value)) {
            return $value;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false) {
            throw new \UnexpectedValueException("Patient flag column {$column} is not an integer");
        }

        return $parsed;
    }

    /**
     * @param array<mixed> $row
     */
    private static function stringOf(array $row, string $column): string
    {
        return self::nullableStringOf($row, $column) ?? '';
    }

    /**
     * @param array<mixed> $row
     */
    private static function nullableStringOf(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;
        if ($value === null || is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }

        throw new \UnexpectedValueException("Patient flag column {$column} is not text");
    }
}
