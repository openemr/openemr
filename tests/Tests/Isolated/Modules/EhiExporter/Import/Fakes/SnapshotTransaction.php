<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes;

use OpenEMR\Modules\EhiExporter\Import\Batch\Transaction;

/**
 * Rolls the in-memory store and importer back to where they were when an action throws.
 */
final class SnapshotTransaction implements Transaction
{
    public int $rollbacks = 0;

    public function __construct(private readonly InMemoryBatchStore $store, private readonly FakeTableImporter $importer)
    {
    }

    public function run(callable $action): mixed
    {
        $batches = $this->store->batches;
        $mappings = $this->store->mappings;
        $records = $this->importer->records;
        try {
            return $action();
        } catch (\Throwable $e) {
            $this->store->batches = $batches;
            $this->store->mappings = $mappings;
            $this->importer->records = $records;
            $this->rollbacks++;
            throw $e;
        }
    }
}
