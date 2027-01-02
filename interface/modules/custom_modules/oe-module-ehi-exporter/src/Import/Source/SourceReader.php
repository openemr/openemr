<?php

/**
 * A readable source of tables and rows for the EHI import pipeline.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Source;

/**
 * Supplies table-shaped rows regardless of the original source format.
 */
interface SourceReader
{
    /**
     * Tables made available by this source, in a deterministic order.
     *
     * @return list<string>
     */
    public function tables(): array;

    public function has(string $table): bool;

    /**
     * @return list<string> column names in the pipeline's target source format
     */
    public function columns(string $table): array;

    /**
     * @return \Generator<int, SourceRow>
     */
    public function rows(string $table): \Generator;

    /**
     * SHA-256 over the source data used for the requested tables.
     *
     * @param list<string> $tables
     */
    public function hash(array $tables): string;
}
