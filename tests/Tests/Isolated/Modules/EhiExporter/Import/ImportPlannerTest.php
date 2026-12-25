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
use OpenEMR\Modules\EhiExporter\Import\Batch\Mapping;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportPlanner;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\RowAction;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\TablePlan;
use OpenEMR\Modules\EhiExporter\Import\Source\EhiCsvReader;
use OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes\FakeTableImporter;
use OpenEMR\Tests\Isolated\Modules\EhiExporter\Import\Fakes\InMemoryBatchStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class ImportPlannerTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ModuleAutoloader::register();
    }

    private static function plan(string $csv, InMemoryBatchStore $store = new InMemoryBatchStore()): TablePlan
    {
        $files = new Filesystem(new InMemoryFilesystemAdapter());
        $files->write('widgets.csv', $csv);
        return (new ImportPlanner($store))->plan(new EhiCsvReader($files), new FakeTableImporter(), 'legacy');
    }

    public function testHandsEachNewRowToTheImporter(): void
    {
        $plan = self::plan("id,name,match\n1,A,\n2,B,42\n3,C,42|43\n4,D,bad\n");

        self::assertSame(
            [RowAction::Insert, RowAction::Link, RowAction::Ambiguous, RowAction::Invalid],
            array_map(static fn($row): RowAction => $row->action, $plan->rows)
        );
        self::assertSame(['id', 'name', 'match'], $plan->sourceColumns);
    }

    public function testRejectsARowWithoutASourceId(): void
    {
        $plan = self::plan("id,name\n ,A\n");

        self::assertSame(RowAction::Invalid, $plan->rows[0]->action);
        self::assertSame(['No source id in column id'], $plan->rows[0]->messages);
    }

    public function testRejectsARepeatedSourceId(): void
    {
        $plan = self::plan("id,name\n1,A\n1,B\n");

        self::assertSame(RowAction::Insert, $plan->rows[0]->action);
        self::assertSame(RowAction::Invalid, $plan->rows[1]->action);
        self::assertSame(['Source id is repeated from line 2'], $plan->rows[1]->messages);
    }

    public function testSkipsRowsAnEarlierBatchImportedFromTheSameSystem(): void
    {
        $store = new InMemoryBatchStore();
        $store->addMapping(new Mapping(1, 'legacy', 'widgets', '1', 'openemr_widgets', 100, true));
        $store->addMapping(new Mapping(1, 'other', 'widgets', '2', 'openemr_widgets', 101, true));

        $plan = self::plan("id,name\n1,A\n2,B\n", $store);

        self::assertSame(RowAction::Skip, $plan->rows[0]->action);
        self::assertSame(100, $plan->rows[0]->targetId);
        self::assertSame(RowAction::Insert, $plan->rows[1]->action);
    }

    public function testSortsTheFileColumnsByUse(): void
    {
        $plan = self::plan("id,uuid,name,colour\n1,x,A,red\n");

        self::assertSame(['name'], $plan->writtenColumns());
        self::assertSame(['id' => 'source id', 'uuid' => 'new uuid'], $plan->ignoredColumns());
        self::assertSame(['colour'], $plan->unknownColumns());
        self::assertSame(1, $plan->count(RowAction::Insert));
        self::assertSame([], $plan->blockingRows());
    }
}
