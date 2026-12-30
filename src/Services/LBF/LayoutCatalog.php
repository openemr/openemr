<?php

/**
 * LBF layout metadata.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF;

use OpenEMR\Common\Database\SqlQueryException;

class LayoutCatalog
{
    /**
     * @param Queries $sql Database access, or a test fake.
     */
    public function __construct(
        private readonly Queries $sql = new Queries()
    ) {
    }

    /**
     * Active LBF layouts for the rules editor dropdown.
     *
     * @return list<array{form_id:string,title:string}>
     */
    public function listLbfForms(): array
    {
        $rows = $this->sql->fetchRecords(
            "SELECT grp_form_id, grp_title FROM layout_group_properties " .
            "WHERE grp_form_id LIKE 'LBF%' AND grp_group_id = '' AND grp_activity = 1 " .
            "ORDER BY grp_title, grp_form_id"
        );
        $out = [];
        foreach ($rows as $raw) {
            $row = Values::assocRow($raw);
            if ($row === null) {
                continue;
            }
            $formId = Values::rowString($row, 'grp_form_id');
            if ($formId === '' || !Identifiers::isLayoutId($formId)) {
                continue;
            }
            $title = Values::rowString($row, 'grp_title');
            $out[] = [
                'form_id' => $formId,
                'title' => $title !== '' ? $title : $formId,
            ];
        }
        return $out;
    }

    /**
     * True when $formId is an active LBF layout (LBF%, top-level, activity 1).
     */
    public function isActiveLbfForm(string $formId): bool
    {
        if (!Identifiers::isLayoutId($formId) || !str_starts_with($formId, 'LBF')) {
            return false;
        }
        $row = $this->sql->querySingleRow(
            "SELECT grp_form_id FROM layout_group_properties " .
            "WHERE grp_form_id = ? AND grp_group_id = '' AND grp_activity = 1",
            [$formId]
        );
        $assoc = Values::assocRow(is_array($row) ? $row : null);
        return $assoc !== null && Values::rowString($assoc, 'grp_form_id') === $formId;
    }

    /**
     * @throws \InvalidArgumentException When the form is not an active LBF layout.
     */
    public function assertActiveLbfForm(string $formId): void
    {
        if (!$this->isActiveLbfForm($formId)) {
            throw new \InvalidArgumentException('Form is not an active LBF layout.');
        }
    }

    /**
     * Visible fields on one layout, keyed by field_id.
     *
     * @return array<string, array{data_type:int,title:string,list_id:string,seq:int,group_id:string,source:string,edit_options:string,max_length:int}>
     */
    public function fieldMeta(string $formId): array
    {
        Identifiers::assertLayoutId($formId);
        $rows = $this->sql->fetchRecords(
            "SELECT field_id, data_type, title, list_id, seq, group_id, source, edit_options, max_length FROM layout_options " .
            "WHERE form_id = ? AND field_id != '' AND uor > 0 ORDER BY group_id, seq",
            [$formId]
        );
        $out = [];
        foreach ($rows as $raw) {
            $row = Values::assocRow($raw);
            if ($row === null) {
                continue;
            }
            $fieldId = Values::rowString($row, 'field_id');
            if ($fieldId === '') {
                continue;
            }
            $out[$fieldId] = [
                'data_type' => Values::rowInt($row, 'data_type'),
                'title' => Values::rowString($row, 'title'),
                'list_id' => Values::rowString($row, 'list_id'),
                'seq' => Values::rowInt($row, 'seq'),
                'group_id' => Values::rowString($row, 'group_id'),
                'source' => Values::rowString($row, 'source'),
                'edit_options' => Values::rowString($row, 'edit_options'),
                'max_length' => Values::rowInt($row, 'max_length'),
            ];
        }
        return $out;
    }

    /**
     * Destination textarea for generated text. Does not create layout_options rows.
     *
     * A stored field is used only if it still exists as a textarea. If that
     * configured target is invalid, return no field rather than another one.
     */
    public function paragraphField(string $formId): string
    {
        Identifiers::assertLayoutId($formId);
        $row = Values::assocRow($this->sql->querySingleRow(
            "SELECT paragraph_field_id FROM lbf_statement_forms WHERE form_id = ?",
            [$formId]
        ));
        $meta = $this->fieldMeta($formId);
        if ($row !== null) {
            $configured = Values::rowString($row, 'paragraph_field_id');
            if ($configured !== '') {
                return self::textareaId($meta, $configured);
            }
        }
        $summary = self::textareaId($meta, 'summary_comments');
        if ($summary !== '') {
            return $summary;
        }

        return '';
    }

    /**
     * The configured destination, or empty when this layout has none.
     * Does not fall back to summary_comments.
     */
    public function configuredParagraphField(string $formId): string
    {
        Identifiers::assertLayoutId($formId);
        $row = Values::assocRow($this->sql->querySingleRow(
            "SELECT paragraph_field_id FROM lbf_statement_forms WHERE form_id = ?",
            [$formId]
        ));
        if ($row === null) {
            return '';
        }
        $configured = Values::rowString($row, 'paragraph_field_id');
        if ($configured === '') {
            return '';
        }


        return self::textareaId($this->fieldMeta($formId), $configured);
    }

    /**
     * Field this save must not clobber.
     *
     * A layout with no configured destination and no rules has nothing
     * to protect, including summary_comments. A missing statement table
     * is the same as no rules. A failed read of the destination is
     * ignored only when this layout has no rules.
     *
     * @throws \InvalidArgumentException When the form is not an active LBF layout.
     * @throws SqlQueryException When the destination cannot be read and rules exist.
     */
    public function protectedParagraphField(string $formId): string
    {
        Identifiers::assertLayoutId($formId);
        $formsFailed = null;
        $configured = '';
        try {
            $configured = $this->configuredParagraphField($formId);
        } catch (SqlQueryException $e) {
            if (!self::missingStatementTable($e)) {
                $formsFailed = $e;
            }
        }
        if (!$this->hasRules($formId)) {
            return '';
        }
        if ($formsFailed instanceof SqlQueryException) {
            throw $formsFailed;
        }
        if ($configured !== '') {
            return $configured;
        }

        return self::textareaId($this->fieldMeta($formId), 'summary_comments');
    }

    /**
     * True when this layout has at least one statement rule.
     *
     * A missing rules table means the feature is not installed.
     *
     * @throws SqlQueryException When the rules table cannot be read for another reason.
     */
    public function hasRules(string $formId): bool
    {
        Identifiers::assertLayoutId($formId);
        try {
            $row = Values::assocRow($this->sql->querySingleRow(
                "SELECT id FROM lbf_statement_rules WHERE form_id = ? LIMIT 1",
                [$formId]
            ));
        } catch (SqlQueryException $e) {
            if (self::missingStatementTable($e)) {
                return false;
            }
            throw $e;
        }

        return $row !== null;
    }

    /**
     * True when the driver says the statement table is not there.
     */
    public static function missingStatementTable(SqlQueryException $error): bool
    {
        $cause = $error->getPrevious()?->getMessage() ?? '';
        if (str_starts_with($cause, 'SQL error number: ')) {
            return str_starts_with($cause, 'SQL error number: 1146.');
        }
        $text = $error->sqlError !== '' ? $error->sqlError : $error->getMessage();

        return $error->getCode() === 1146
            || (str_starts_with($text, "Table '") && str_ends_with($text, "' doesn't exist"));
    }

    /**
     * Layout access rule in section|value form, or empty when the layout has none.
     */
    public function acoSpec(string $formId): string
    {
        if (!Identifiers::isLayoutId($formId)) {
            return '';
        }
        $row = Values::assocRow($this->sql->querySingleRow(
            "SELECT grp_aco_spec FROM layout_group_properties " .
            "WHERE grp_form_id = ? AND grp_group_id = ''",
            [$formId]
        ));
        if ($row === null) {
            return '';
        }

        return Values::rowString($row, 'grp_aco_spec');
    }

    /**
     * @param array<string, array{data_type:int,title:string,list_id:string,seq:int,group_id:string,source:string,edit_options:string,max_length:int}> $meta
     */
    private static function textareaId(array $meta, string $fieldId): string
    {
        if ($fieldId === '' || !isset($meta[$fieldId])) {
            return '';
        }
        $field = $meta[$fieldId];
        if (
            $field['data_type'] !== 3
            || !self::storesInLayout($field['source'])
            || self::showsHistory($field['edit_options'])
            || self::isReadOnly($field['edit_options'])
        ) {
            return '';
        }

        return $fieldId;
    }

    /**
     * A blank source and F are stored on the layout. D, H, and E are not.
     */
    public static function storesInLayout(string $source): bool
    {
        return $source === '' || $source === 'F';
    }

    /**
     * Edit option H fills the box from history, so a generated paragraph would not show there.
     */
    public static function showsHistory(string $editOptions): bool
    {
        return str_contains($editOptions, 'H');
    }

    /**
     * Edit option 0 is read-only. The stock form does not save it, and a
     * generated paragraph must not write it either.
     */
    public static function isReadOnly(string $editOptions): bool
    {
        return str_contains($editOptions, '0');
    }

    /**
     * One lock name for this layout. The database hash is appended by GET_LOCK.
     */
    public static function layoutLockName(string $formId): string
    {
        return 'lf' . substr(md5($formId), 0, 30);
    }

    /**
     * Hold the layout lock around $action. The caller starts its transaction inside $action.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public function withLayoutLock(string $formId, callable $action): mixed
    {
        $name = self::layoutLockName($formId);
        if (!$this->sql->acquireLock($name)) {
            throw new \RuntimeException('The layout could not be locked.');
        }
        try {
            return $action();
        } finally {
            try {
                $this->sql->releaseLock($name);
            } catch (SqlQueryException $releaseFailure) {
                \OpenEMR\BC\ServiceContainer::getLogger()->error('Could not release the layout lock', [
                    'exception' => $releaseFailure,
                ]);
            }
        }
    }

    /**
     * Store which textarea on this layout receives generated statements.
     */
    public function saveParagraphField(string $formId, string $fieldId): void
    {
        $this->withLayoutLock($formId, function () use ($formId, $fieldId): void {
            $this->sql->inTransaction(function () use ($formId, $fieldId): void {
                $this->writeParagraphField($formId, $fieldId);
            });
        });
    }

    /**
     * Replace the paragraph destination. The caller holds the layout lock and the transaction.
     */
    private function writeParagraphField(string $formId, string $fieldId): void
    {
        $this->assertActiveLbfForm($formId);
        Identifiers::assertFieldId($fieldId);
        $meta = $this->fieldMeta($formId);
        $chosen = $meta[$fieldId] ?? null;
        if (
            $chosen === null
            || $chosen['data_type'] !== 3
            || !self::storesInLayout($chosen['source'])
            || self::showsHistory($chosen['edit_options'])
            || self::isReadOnly($chosen['edit_options'])
        ) {
            throw new \InvalidArgumentException('Paragraph field must be a textarea on this layout.');
        }
        $this->sql->sqlStatementThrowException(
            "REPLACE INTO lbf_statement_forms (form_id, paragraph_field_id) VALUES (?, ?)",
            [$formId, $fieldId]
        );
    }

    /**
     * Create stmt_paragraph on this layout when an administrator asks for it.
     */
    public function ensureParagraphField(string $formId): string
    {
        return $this->withLayoutLock($formId, fn (): string => $this->sql->inTransaction(fn (): string => $this->insertParagraphField($formId)));
    }

    /**
     * Insert stmt_paragraph when it is missing, then store it as the destination.
     * The caller holds the layout lock and the transaction.
     */
    private function insertParagraphField(string $formId): string
    {
        $this->assertActiveLbfForm($formId);
        Identifiers::assertLayoutId($formId);
        $configured = $this->configuredParagraphField($formId);
        if ($configured !== '') {
            return $configured;
        }
        $exists = Values::assocRow($this->sql->querySingleRow(
            "SELECT field_id FROM layout_options WHERE form_id = ? AND field_id = 'stmt_paragraph'",
            [$formId]
        ));
        $existingId = $exists !== null ? Values::rowString($exists, 'field_id') : '';
        if ($existingId === '') {
            $group = Values::assocRow($this->sql->querySingleRow(
                "SELECT grp_group_id FROM layout_group_properties " .
                "WHERE grp_form_id = ? AND grp_group_id != '' ORDER BY grp_seq LIMIT 1",
                [$formId]
            ));
            $gid = '1';
            if ($group !== null) {
                $fromGroup = Values::rowString($group, 'grp_group_id');
                if ($fromGroup !== '') {
                    $gid = $fromGroup;
                }
            }
            $this->sql->sqlStatementThrowException(
                "INSERT INTO layout_options (form_id, field_id, group_id, title, seq, data_type, uor, " .
                "fld_length, max_length, list_id, titlecols, datacols, default_value, edit_options, " .
                "description, fld_rows, list_backup_id, source, conditions, validation, codes) VALUES (" .
                "?, 'stmt_paragraph', ?, 'Generated statements', 1, 3, 1, 40, 0, '', 1, 6, '', '', " .
                "'Narrative written by Form statements. Printed on the form PDF.', 4, '', 'F', NULL, NULL, '')",
                [$formId, $gid]
            );
            // The form and its PDF show this as the layout revision, as the layout editor does.
            $this->sql->sqlStatementThrowException(
                "UPDATE layout_group_properties SET grp_last_update = CURRENT_TIMESTAMP " .
                "WHERE grp_form_id = ? AND grp_group_id = ''",
                [$formId]
            );
        }
        $this->writeParagraphField($formId, 'stmt_paragraph');

        return 'stmt_paragraph';
    }
}
