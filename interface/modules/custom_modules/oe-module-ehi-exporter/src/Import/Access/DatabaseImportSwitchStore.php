<?php

/**
 * Stores the import switch in ehi_import_switch, which holds at most one row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Access;

use OpenEMR\Common\Database\QueryUtils;

final readonly class DatabaseImportSwitchStore implements ImportSwitchStore
{
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    public function current(): ?ImportWindow
    {
        $row = QueryUtils::querySingleRow(
            'SELECT enabled_at, enabled_until, enabled_by FROM ehi_import_switch WHERE id = 1'
        );
        if (!is_array($row)) {
            return null;
        }
        return new ImportWindow(
            self::toDate($row['enabled_at'] ?? null),
            self::toDate($row['enabled_until'] ?? null),
            self::toInt($row['enabled_by'] ?? null),
        );
    }

    public function save(ImportWindow $window): void
    {
        QueryUtils::sqlStatementThrowException(
            'REPLACE INTO ehi_import_switch (id, enabled_at, enabled_until, enabled_by) VALUES (1, ?, ?, ?)',
            [
                $window->enabledAt->format(self::DATE_FORMAT),
                $window->enabledUntil->format(self::DATE_FORMAT),
                $window->enabledBy,
            ]
        );
    }

    public function clear(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM ehi_import_switch WHERE id = 1');
    }

    private static function toDate(mixed $value): \DateTimeImmutable
    {
        if (!is_string($value)) {
            throw new \UnexpectedValueException('Expected a date from the database');
        }
        $date = \DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $value);
        if ($date === false) {
            throw new \UnexpectedValueException('Expected a date from the database');
        }
        return $date;
    }

    private static function toInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }
        throw new \UnexpectedValueException('Expected an integer from the database');
    }
}
