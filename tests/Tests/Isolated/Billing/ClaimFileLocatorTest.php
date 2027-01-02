<?php

/**
 * Isolated tests for ClaimFileLocator.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aashna <aashna.v01@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToReadFile;
use OpenEMR\Billing\BillingProcessor\ClaimFileLocator;
use OpenEMR\Services\Storage\Location;
use OpenEMR\Services\Storage\ManagerInterface;
use PHPUnit\Framework\TestCase;

final class ClaimFileLocatorTest extends TestCase
{
    public function testReadReturnsSharedStorageBatchAndSetsPdfContentType(): void
    {
        $flysystem = new Filesystem(new InMemoryFilesystemAdapter());
        $flysystem->write('edi/2026-12-29-120000-batch-abcd1234.pdf', '%PDF-1.4');

        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($flysystem);

        $locator = new ClaimFileLocator($storageManager);
        $result = $locator->read('2026-12-29-120000-batch-abcd1234.pdf');

        $this->assertNotNull($result);
        $this->assertSame('%PDF-1.4', $result['contents']);
        $this->assertSame('application/pdf', $result['contentType']);
        $this->assertNull($result['cleanup']);
    }

    public function testReadReturnsCleanupClosureForTemporaryPreview(): void
    {
        $flysystem = new Filesystem(new InMemoryFilesystemAdapter());
        $flysystem->write('edi/tmp/2026-12-29-120000-batch-abcd1234.pdf', '%PDF-TMP');

        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($flysystem);

        $locator = new ClaimFileLocator($storageManager);
        $result = $locator->read('2026-12-29-120000-batch-abcd1234.pdf', 'tmp');

        $this->assertNotNull($result);
        $this->assertSame('%PDF-TMP', $result['contents']);
        $this->assertTrue($flysystem->fileExists('edi/tmp/2026-12-29-120000-batch-abcd1234.pdf'));
        $this->assertNotNull($result['cleanup']);

        ($result['cleanup'])();
        $this->assertFalse($flysystem->fileExists('edi/tmp/2026-12-29-120000-batch-abcd1234.pdf'));
    }

    public function testReadRejectsNonBatchTemporaryFilenames(): void
    {
        $flysystem = new Filesystem(new InMemoryFilesystemAdapter());
        $flysystem->write('edi/tmp/other-secret.txt', 'SECRET');

        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($flysystem);

        $locator = new ClaimFileLocator($storageManager);
        $this->assertNull($locator->read('other-secret.txt', 'tmp'));
    }

    public function testReadFallsBackToLocalEdiWhenSharedStorageReadFails(): void
    {
        $siteDir = sys_get_temp_dir() . '/openemr-locator-' . bin2hex(random_bytes(6));
        $ediDir = $siteDir . DIRECTORY_SEPARATOR . 'documents' . DIRECTORY_SEPARATOR . 'edi';
        mkdir($ediDir, 0770, true);
        $filename = '2026-12-29-120000-batch-fallback.txt';
        file_put_contents($ediDir . DIRECTORY_SEPARATOR . $filename, 'LEGACY-LOCAL');

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->with('edi/' . $filename)->willReturn(true);
        $filesystem->method('read')->with('edi/' . $filename)->willThrowException(UnableToReadFile::fromLocation('edi/' . $filename));

        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($filesystem);

        $previousSiteDir = $GLOBALS['OE_SITE_DIR'] ?? null;
        $GLOBALS['OE_SITE_DIR'] = $siteDir;
        try {
            $locator = new ClaimFileLocator($storageManager);
            $result = $locator->read($filename);

            $this->assertNotNull($result);
            $this->assertSame('LEGACY-LOCAL', $result['contents']);
            $this->assertSame('text/plain', $result['contentType']);
            $this->assertNull($result['cleanup']);
        } finally {
            if ($previousSiteDir === null) {
                unset($GLOBALS['OE_SITE_DIR']);
            } else {
                $GLOBALS['OE_SITE_DIR'] = $previousSiteDir;
            }
            @unlink($ediDir . DIRECTORY_SEPARATOR . $filename);
            @rmdir($ediDir);
            @rmdir($siteDir . DIRECTORY_SEPARATOR . 'documents');
            @rmdir($siteDir);
        }
    }
}
