<?php

/**
 * Reads the configuration rows that the configuration-saved events carry: a pick
 * list's list_options rows and the stored global settings. Reads are not written to
 * the audit log; they only feed the events.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Configuration;

use OpenEMR\Common\Database\QueryUtils;

final class ConfigurationSnapshotRepository
{
    /**
     * The list's list_options rows ordered by option_id: the columns the list
     * editor sets, each as a string or null. The timestamp columns are left out,
     * because the editor rewrites every row on save and they would change each time.
     *
     * @param bool $lockForSave read with FOR UPDATE, inside a transaction, so a
     *                          competing save of the list waits until this one
     *                          commits and then reads what it committed
     * @return list<array<string, ?string>>
     */
    public function listOptions(string $listId, bool $lockForSave = false): array
    {
        $sql = <<<'SQL'
            SELECT
                `list_id`,
                `option_id`,
                `title`,
                `seq`,
                `is_default`,
                `option_value`,
                `mapping`,
                `notes`,
                `codes`,
                `toggle_setting_1`,
                `toggle_setting_2`,
                `activity`,
                `subtype`,
                `edit_options`
            FROM `list_options`
            WHERE `list_id` = ?
            ORDER BY `option_id`
            SQL;
        $rows = QueryUtils::fetchRecordsNoLog($sql . ($lockForSave ? ' FOR UPDATE' : ''), [$listId]);
        return array_map(self::normalizeRow(...), $rows);
    }

    /**
     * The stored global settings by gl_name, each as its list of stored values in
     * gl_index order (a multiple-choice setting has one row per value).
     *
     * @param bool $lockForSave read with FOR UPDATE, inside a transaction, so a
     *                          competing save waits until this one commits and
     *                          then reads what it committed
     * @return array<string, list<string>>
     */
    public function globals(bool $lockForSave = false): array
    {
        $rows = QueryUtils::fetchRecordsNoLog(
            'SELECT `gl_name`, `gl_value` FROM `globals` ORDER BY `gl_name`, `gl_index`' . ($lockForSave ? ' FOR UPDATE' : '')
        );
        $values = [];
        foreach ($rows as $row) {
            $normalized = self::normalizeRow($row);
            $values[$normalized['gl_name'] ?? ''][] = $normalized['gl_value'] ?? '';
        }
        return $values;
    }

    /**
     * A database row with string column names and each value as a string or null.
     *
     * @param array<mixed> $row
     * @return array<string, ?string>
     */
    private static function normalizeRow(array $row): array
    {
        $normalized = [];
        foreach ($row as $column => $value) {
            $normalized[(string) $column] = match (true) {
                $value === null => null,
                is_string($value) => $value,
                is_int($value), is_float($value) => (string) $value,
                is_bool($value) => $value ? '1' : '0',
                default => null,
            };
        }
        return $normalized;
    }
}
