<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Pipeline;

use OpenEMR\Modules\EhiExporter\Import\Source\SourceRow;

/**
 * Imports the rows of one EHI table through OpenEMR's services.
 */
interface TableImporter
{
    /** The EHI table this importer reads, e.g. insurance_companies */
    public function table(): string;

    /** The OpenEMR table its records end up in */
    public function targetTable(): string;

    /** The source column holding each row's id in the source system */
    public function sourceIdColumn(): string;

    /**
     * @return list<string> source columns the importer writes
     */
    public function writtenColumns(): array;

    /**
     * @return array<string, string> source columns the importer reads but does not write, with the reason
     */
    public function ignoredColumns(): array;

    /**
     * Validates the row and looks for an OpenEMR record that already holds it.
     * Returns an Insert, Link, Ambiguous or Invalid row; it never writes.
     */
    public function plan(SourceRow $row, string $sourceId): PlannedRow;

    /**
     * Writes a row planned as RowAction::Insert and returns the new record's id.
     */
    public function insert(PlannedRow $row): int;

    /**
     * Deletes a record this importer created, for rollback.
     *
     * @throws ImportException when other records still refer to it
     */
    public function delete(int $targetId): void;
}
