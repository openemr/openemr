<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/OpenPgpTestAutoload.php';
}

namespace OpenEMR\Tests\Isolated\Modules\OpenPgp {

    use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferFile;
    use OpenEMR\Modules\OpenPgp\Transfer\TransferInnerArchive;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;
    use ZipArchive;

    #[Group('isolated')]
    final class TransferInnerArchiveTest extends TestCase
    {
        public function testBuildAndParseRoundTrip(): void
        {
            $archive = new TransferInnerArchive();
            $bytes = $archive->build([new TransferFile('docs/note.txt', "hello\n")]);
            $parsed = $archive->parse($bytes);
            $this->assertSame("hello\n", $parsed['files']['docs/note.txt']);
            $this->assertSame('docs/note.txt', $parsed['manifest']->files[0]['path']);
        }

        public function testParseRejectsTooManyEntries(): void
        {
            $tmp = tempnam(sys_get_temp_dir(), 'oe-xfer-test-');
            $this->assertNotFalse($tmp);
            $zipPath = $tmp . '.zip';
            @unlink($tmp);
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
            $zip->addFromString('manifest.json', '{"version":1,"files":[]}');
            for ($i = 0; $i < TransferInnerArchive::MAX_ENTRIES; $i++) {
                $zip->addFromString('docs/f' . $i . '.txt', 'x');
            }
            $zip->close();
            $bytes = file_get_contents($zipPath);
            @unlink($zipPath);
            $this->assertNotFalse($bytes);

            $this->expectException(OpenPgpCryptoException::class);
            (new TransferInnerArchive())->parse($bytes);
        }

        public function testParseCleansTempDirWhenManifestMissing(): void
        {
            $tmp = tempnam(sys_get_temp_dir(), 'oe-xfer-test-');
            $this->assertNotFalse($tmp);
            $zipPath = $tmp . '.zip';
            @unlink($tmp);
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
            $zip->addFromString('docs/note.txt', 'x');
            $zip->close();
            $bytes = file_get_contents($zipPath);
            @unlink($zipPath);
            $this->assertNotFalse($bytes);

            $before = glob(sys_get_temp_dir() . '/oe-xfer-*') ?: [];
            try {
                (new TransferInnerArchive())->parse($bytes);
                $this->fail('Expected missing manifest to fail');
            } catch (OpenPgpCryptoException) {
                $after = glob(sys_get_temp_dir() . '/oe-xfer-*') ?: [];
                $this->assertSame($before, $after);
            }
        }

        public function testParseCleansTempDirWhenZipIsInvalid(): void
        {
            $before = glob(sys_get_temp_dir() . '/oe-xfer-*') ?: [];
            try {
                (new TransferInnerArchive())->parse('not-a-zip');
                $this->fail('Expected invalid zip to fail');
            } catch (OpenPgpCryptoException) {
                $after = glob(sys_get_temp_dir() . '/oe-xfer-*') ?: [];
                $this->assertSame($before, $after);
            }
        }

        public function testBuildRejectsTooManyFiles(): void
        {
            $files = [];
            for ($i = 0; $i < TransferInnerArchive::MAX_ENTRIES; $i++) {
                $files[] = new TransferFile('docs/f' . $i . '.txt', 'x');
            }
            $this->expectException(OpenPgpCryptoException::class);
            (new TransferInnerArchive())->build($files);
        }
    }
}
