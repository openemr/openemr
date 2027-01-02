<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Source;

/**
 * One data row of a source table, with its values keyed by column name.
 */
final readonly class SourceRow
{
    /**
     * @param string $table EHI table the row belongs to
     * @param int $line Line in the file, counting the header as line 1, for error messages
     * @param array<string, string> $values
     */
    public function __construct(
        public string $table,
        public int $line,
        public array $values,
    ) {
    }

    /**
     * The trimmed value of a column, or null when the column is missing or blank.
     * The EHI exporter writes NULL as an empty field, so blank means "no value".
     */
    public function value(string $column): ?string
    {
        $value = trim($this->values[$column] ?? '');
        return $value === '' ? null : $value;
    }
}
