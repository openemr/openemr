<?php

/**
 * Isolated tests for CsvRowReader
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Utils;

use OpenEMR\Common\Utils\CsvRowReader;
use PHPUnit\Framework\TestCase;

final class CsvRowReaderTest extends TestCase
{
    /**
     * @return resource
     */
    private function streamOf(string $contents)
    {
        $handle = fopen('php://memory', 'r+');
        self::assertNotFalse($handle);
        fwrite($handle, $contents);
        rewind($handle);
        return $handle;
    }

    /**
     * @return list<array<int, string|null>>
     */
    private function readAll(string $contents): array
    {
        $handle = $this->streamOf($contents);
        $rows = [];
        foreach (CsvRowReader::rows($handle, 1024) as $row) {
            $rows[] = $row;
        }
        fclose($handle);
        return $rows;
    }

    public function testFileWithFinalNewlineYieldsOnlyDataRows(): void
    {
        self::assertSame(
            [['LBFVIA', 'IPPF2', '1'], ['LBFVIA', 'IPPF2', '2']],
            $this->readAll("LBFVIA,IPPF2,1\nLBFVIA,IPPF2,2\n")
        );
    }

    public function testFileWithoutFinalNewlineYieldsSameRows(): void
    {
        self::assertSame(
            [['LBFVIA', 'IPPF2', '1'], ['LBFVIA', 'IPPF2', '2']],
            $this->readAll("LBFVIA,IPPF2,1\nLBFVIA,IPPF2,2")
        );
    }

    public function testBlankLineInMiddleIsYieldedNotSkippedSilently(): void
    {
        $rows = $this->readAll("A,B,1\n\nA,B,2\n");
        self::assertCount(3, $rows);
        self::assertSame(['A', 'B', '1'], $rows[0]);
        self::assertSame([null], $rows[1]);
        self::assertSame(['A', 'B', '2'], $rows[2]);
    }

    public function testEmptyFileYieldsNoRows(): void
    {
        self::assertSame([], $this->readAll(''));
    }

    public function testLoopOverRowsWithCountDoesNotThrowOnFinalNewline(): void
    {
        // Same shape as the legacy loops that call count() on each row.
        $handle = $this->streamOf("A,B,C\nshort\nD,E,F\n");
        $kept = 0;
        foreach (CsvRowReader::rows($handle, 1024) as $acsv) {
            if (count($acsv) < 3) {
                continue;
            }
            $kept++;
        }
        fclose($handle);
        self::assertSame(2, $kept);
    }
}
