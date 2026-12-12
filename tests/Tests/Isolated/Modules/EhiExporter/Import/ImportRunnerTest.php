<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter\Import;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use OpenEMR\Modules\EhiExporter\Import\Batch\BatchStatus;
use OpenEMR\Modules\EhiExporter\Import\Batch\NewBatch;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportException;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportPlanner;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportRunner;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\TablePlan;
use OpenEMR\Modules\EhiExporter\Import\Source\EhiCsvReader;
use OpenEMR\Modules\EhiExporter\Import\Source\SourceFormat;
use OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes\FakeTableImporter;
use OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes\InMemoryBatchStore;
use OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes\SnapshotTransaction;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class ImportRunnerTest extends TestCase
{
    private InMemoryBatchStore $store;
    private FakeTableImporter $importer;
    private SnapshotTransaction $transaction;
    private ImportRunner $runner;

    public static function setUpBeforeClass(): void
    {
        ModuleAutoloader::register();
    }

    protected function setUp(): void
    {
        $this->store = new InMemoryBatchStore();
        $this->importer = new FakeTableImporter();
        $this->transaction = new SnapshotTransaction($this->store, $this->importer);
        $this->runner = new ImportRunner($this->store, $this->transaction, ['widgets' => $this->importer]);
    }

    /**
     * @return list<TablePlan>
     */
    private function plan(string $csv): array
    {
        $files = new Filesystem(new InMemoryFilesystemAdapter());
        $files->write('widgets.csv', $csv);
        return [(new ImportPlanner($this->store))->plan(new EhiCsvReader($files), $this->importer, 'legacy')];
    }

    private static function batch(): NewBatch
    {
        return new NewBatch(SourceFormat::EhiCsv, 'legacy', '/import', str_repeat('0', 64), 1);
    }

    public function testRunInsertsLinksAndRecordsACompletedBatch(): void
    {
        [$batchId, $counts] = $this->runner->run($this->plan("id,name,match\n1,A,\n2,B,42\n3,C,\n"), self::batch());

        self::assertSame([3, 2, 1, 0], [$counts->read, $counts->inserted, $counts->linked, $counts->skipped]);
        self::assertSame([100 => ['name' => 'A'], 101 => ['name' => 'C']], $this->importer->records);
        self::assertSame(BatchStatus::Completed, $this->store->find($batchId)?->status);
        self::assertSame(
            [['1', 100, true], ['2', 42, false], ['3', 101, true]],
            array_map(static fn($mapping): array => [$mapping->sourceId, $mapping->targetId, $mapping->created], $this->store->mappings)
        );
    }

    public function testASecondRunSkipsWhatTheFirstImported(): void
    {
        $this->runner->run($this->plan("id,name\n1,A\n"), self::batch());

        [, $counts] = $this->runner->run($this->plan("id,name\n1,A\n2,B\n"), self::batch());

        self::assertSame([2, 1, 0, 1], [$counts->read, $counts->inserted, $counts->linked, $counts->skipped]);
        self::assertCount(2, $this->importer->records);
    }

    public function testRunRefusesToStartWithBlockingRows(): void
    {
        try {
            $this->runner->run($this->plan("id,name,match\n1,A,\n2,B,bad\n3,C,1|2\n"), self::batch());
            self::fail('Expected the run to refuse');
        } catch (ImportException $e) {
            self::assertSame('2 rows are ambiguous or invalid; fix them before importing', $e->getMessage());
        }
        self::assertSame([], $this->store->batches);
        self::assertSame([], $this->importer->records);
    }

    public function testAFailedRunWritesNothingAndIsRecordedAsFailed(): void
    {
        $this->importer->failOnName = 'B';

        try {
            $this->runner->run($this->plan("id,name\n1,A\n2,B\n"), self::batch());
            self::fail('Expected the run to fail');
        } catch (\RuntimeException $e) {
            self::assertSame('insert failed', $e->getMessage());
        }
        self::assertSame([], $this->importer->records);
        self::assertSame([], $this->store->mappings);
        $batch = $this->store->find(1);
        self::assertNotNull($batch);
        self::assertSame(BatchStatus::Failed, $batch->status);
        self::assertSame(2, $batch->counts->read);
    }

    public function testDryRunCountsEverythingAndKeepsNothing(): void
    {
        $counts = $this->runner->dryRun($this->plan("id,name,match\n1,A,\n2,B,42\n3,C,bad\n"), self::batch());

        self::assertSame([3, 1, 1, 0], [$counts->read, $counts->inserted, $counts->linked, $counts->skipped]);
        self::assertSame(1, $this->transaction->rollbacks);
        self::assertSame([], $this->importer->records);
        self::assertSame([], $this->store->batches);
        self::assertSame([], $this->store->mappings);
    }

    public function testRollbackDeletesCreatedRecordsNewestFirstAndKeepsLinkedOnes(): void
    {
        [$batchId] = $this->runner->run($this->plan("id,name,match\n1,A,\n2,B,42\n3,C,\n"), self::batch());

        self::assertSame(2, $this->runner->rollback($batchId));
        self::assertSame([101, 100], $this->importer->deleted);
        self::assertSame([], $this->store->mappings);
        self::assertSame(BatchStatus::RolledBack, $this->store->find($batchId)?->status);
    }

    public function testRollbackChangesNothingWhenARecordIsStillReferenced(): void
    {
        [$batchId] = $this->runner->run($this->plan("id,name\n1,A\n2,B\n"), self::batch());
        $this->importer->referenced = [100];

        try {
            $this->runner->rollback($batchId);
            self::fail('Expected the rollback to refuse');
        } catch (ImportException) {
        }
        self::assertCount(2, $this->importer->records);
        self::assertCount(2, $this->store->mappings);
        self::assertSame(BatchStatus::Completed, $this->store->find($batchId)?->status);
    }

    public function testRollbackRefusesAnUnknownOrUnfinishedBatch(): void
    {
        [$batchId] = $this->runner->run($this->plan("id,name\n1,A\n"), self::batch());
        $this->runner->rollback($batchId);

        foreach ([$batchId, 99] as $id) {
            try {
                $this->runner->rollback($id);
                self::fail('Expected batch ' . $id . ' to be refused');
            } catch (ImportException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }
}
