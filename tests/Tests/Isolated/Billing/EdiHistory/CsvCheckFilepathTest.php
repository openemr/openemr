<?php

/**
 * csv_check_filepath() finds claim batches in documents/edi and the other types in its history
 * directory, by file name or by full path, and nothing outside documents/edi.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\EdiHistory;

use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CsvCheckFilepathTest extends TestCase
{
    private const BATCH = '2026-12-30-1200-batch.txt';

    private string $site;
    private bool $hadSiteDir;
    private mixed $priorSiteDir;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../../../library/edihistory/edih_csv_inc.php';
    }

    protected function setUp(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $this->hadSiteDir = $globals->has('OE_SITE_DIR');
        $this->priorSiteDir = $globals->get('OE_SITE_DIR');
        $this->site = sys_get_temp_dir() . '/edisite-' . bin2hex(random_bytes(6));
        $globals->set('OE_SITE_DIR', $this->site);
        $fs = new Filesystem();
        $fs->dumpFile($this->site . '/documents/edi/' . self::BATCH, 'ISA');
        $fs->dumpFile($this->site . '/documents/edi/history/f835/remit.835', 'ISA');
        $fs->dumpFile($this->site . '/documents/edi/history/tmp/upload.835', 'ISA');
        $fs->dumpFile($this->site . '/documents/other/' . self::BATCH, 'ISA');
        $fs->dumpFile($this->site . '/documents/other/outside.835', 'ISA');
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        if ($this->hadSiteDir) {
            $globals->set('OE_SITE_DIR', $this->priorSiteDir);
        } else {
            // a null value would still count as set for the tests that run after this one
            $globals->remove('OE_SITE_DIR');
        }
        (new Filesystem())->remove($this->site);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function foundFiles(): iterable
    {
        $batch = '/documents/edi/' . self::BATCH;
        yield 'batch by name' => [self::BATCH, 'ALL', $batch];
        yield 'batch by name and type' => [self::BATCH, 'f837', $batch];
        yield 'batch by full path' => ['{site}' . $batch, 'ALL', $batch];
        yield 'remittance by name' => ['remit.835', 'ALL', '/documents/edi/history/f835/remit.835'];
        yield 'remittance by name and type' => ['remit.835', 'f835', '/documents/edi/history/f835/remit.835'];
        yield 'upload by full path' => ['{site}/documents/edi/history/tmp/upload.835', 'ALL', '/documents/edi/history/tmp/upload.835'];
    }

    #[DataProvider('foundFiles')]
    public function testFilesInTheEdiDirectoryAreFound(string $name, string $type, string $expected): void
    {
        self::assertSame(
            realpath($this->site . $expected),
            csv_check_filepath(str_replace('{site}', $this->site, $name), $type)
        );
    }

    public function testFilesOutsideTheEdiDirectoryAreNotFound(): void
    {
        self::assertSame('', csv_check_filepath($this->site . '/documents/other/outside.835'));
        self::assertSame('', csv_check_filepath($this->site . '/documents/edi/../other/outside.835', 'f835'));
        self::assertSame('', csv_check_filepath(''));
    }

    public function testAnUploadWithoutAFileNameIsNotFound(): void
    {
        self::assertSame('', csv_check_filepath(null));
    }

    public function testANameWithANullByteIsNotFound(): void
    {
        self::assertSame('', csv_check_filepath("bad\0/remit.835"));
        self::assertSame('', csv_check_filepath("bad\0/remit.835", 'f835'));
        self::assertSame('', csv_check_filepath("remit.835\0"));
    }

    public function testAnOutsidePathFindsOnlyTheEdiFileOfThatName(): void
    {
        self::assertSame(
            realpath($this->site . '/documents/edi/' . self::BATCH),
            csv_check_filepath($this->site . '/documents/other/' . self::BATCH)
        );
    }
}
