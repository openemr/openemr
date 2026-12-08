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
     * The list's list_options rows keyed by option_id, each column as a string or null.
     *
     * @return array<string, array<string, ?string>>
     */
    public function listOptions(string $listId): array
    {
        $rows = QueryUtils::fetchRecordsNoLog(
            'SELECT * FROM `list_options` WHERE `list_id` = ? ORDER BY `option_id`',
            [$listId]
        );
        $options = [];
        foreach ($rows as $row) {
            $normalized = self::normalizeRow($row);
            $options[$normalized['option_id'] ?? ''] = $normalized;
        }
        return $options;
    }

    /**
     * The stored global settings by gl_name. A setting with several rows (a
     * multiple-choice setting) is its values joined with commas in gl_index order.
     *
     * @param bool $lockForSave read with FOR UPDATE, inside a transaction, so a
     *                          competing save waits until this one commits and
     *                          then reads what it committed
     * @return array<string, string>
     */
    public function globals(bool $lockForSave = false): array
    {
        $rows = QueryUtils::fetchRecordsNoLog(
            'SELECT `gl_name`, `gl_value` FROM `globals` ORDER BY `gl_name`, `gl_index`' . ($lockForSave ? ' FOR UPDATE' : '')
        );
        $values = [];
        foreach ($rows as $row) {
            $normalized = self::normalizeRow($row);
            $name = $normalized['gl_name'] ?? '';
            $value = $normalized['gl_value'] ?? '';
            $values[$name] = isset($values[$name]) ? $values[$name] . ',' . $value : $value;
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
