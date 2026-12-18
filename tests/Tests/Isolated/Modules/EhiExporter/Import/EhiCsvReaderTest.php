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
use OpenEMR\Modules\EhiExporter\Import\Source\CsvOptions;
use OpenEMR\Modules\EhiExporter\Import\Source\EhiCsvReader;
use OpenEMR\Modules\EhiExporter\Import\Source\SourceRow;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class EhiCsvReaderTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ModuleAutoloader::register();
    }

    /**
     * @param array<string, string> $files
     */
    private static function reader(array $files, ?CsvOptions $options = null): EhiCsvReader
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        foreach ($files as $name => $content) {
            $filesystem->write($name, $content);
        }
        return new EhiCsvReader($filesystem, $options ?? new CsvOptions());
    }

    public function testListsOnlyCsvFilesNamedLikeTables(): void
    {
        $reader = self::reader([
            'patient_data.csv' => "pid\n1\n",
            'insurance_companies.csv' => "id\n1\n",
            'notes.txt' => 'x',
            'Bad Name.csv' => "id\n1\n",
            'sub/forms.csv' => "id\n1\n",
        ]);

        self::assertSame(['insurance_companies', 'patient_data'], $reader->tables());
        self::assertTrue($reader->has('patient_data'));
        self::assertFalse($reader->has('forms'));
    }

    public function testReadsColumnsAndRowsWithTheirLineNumbers(): void
    {
        $reader = self::reader(['t.csv' => "id,name\n7,\"Acme, Inc\"\n8,\n"]);

        self::assertSame(['id', 'name'], $reader->columns('t'));
        $rows = iterator_to_array($reader->rows('t'), false);
        self::assertCount(2, $rows);
        self::assertSame(2, $rows[0]->line);
        self::assertSame(['id' => '7', 'name' => 'Acme, Inc'], $rows[0]->values);
        self::assertSame(3, $rows[1]->line);
        self::assertNull($rows[1]->value('name'));
    }

    public function testFillsMissingTrailingFieldsWithBlanks(): void
    {
        $rows = iterator_to_array(self::reader(['t.csv' => "id,name,attn\n1,Acme\n"])->rows('t'), false);

        self::assertSame(['id' => '1', 'name' => 'Acme', 'attn' => ''], $rows[0]->values);
    }

    public function testStripsAUtf8ByteOrderMark(): void
    {
        $reader = self::reader(['t.csv' => "\xEF\xBB\xBFid,name\n1,A\n"]);

        self::assertSame(['id', 'name'], $reader->columns('t'));
    }

    public function testConvertsOtherEncodingsToUtf8(): void
    {
        $reader = self::reader(['t.csv' => "id,name\n1,Jos\xE9\n"], new CsvOptions(encoding: 'Windows-1252'));

        $rows = iterator_to_array($reader->rows('t'), false);
        self::assertSame('José', $rows[0]->value('name'));
    }

    public function testUsesTheGivenDelimiterAndEnclosure(): void
    {
        $reader = self::reader(['t.csv' => "id;name\n1;'A;B'\n"], new CsvOptions(';', "'"));

        $rows = iterator_to_array($reader->rows('t'), false);
        self::assertSame('A;B', $rows[0]->value('name'));
    }

    public function testHashChangesWithTheContent(): void
    {
        $first = self::reader(['t.csv' => "id\n1\n"])->hash(['t']);
        $same = self::reader(['t.csv' => "id\n1\n"])->hash(['t']);
        $changed = self::reader(['t.csv' => "id\n2\n"])->hash(['t']);

        self::assertSame($first, $same);
        self::assertNotSame($first, $changed);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
    }

    public function testRowValueTrimsAndTreatsBlankAsMissing(): void
    {
        $row = new SourceRow('t', 2, ['a' => '  x ', 'b' => '   ']);

        self::assertSame('x', $row->value('a'));
        self::assertNull($row->value('b'));
        self::assertNull($row->value('missing'));
    }
}
