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
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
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

        $this->assertSame([
            'contents' => '%PDF-1.4',
            'contentType' => 'application/pdf',
        ], $result);
    }

    public function testReadDeletesTemporaryPreviewWhenRequested(): void
    {
        $flysystem = new Filesystem(new InMemoryFilesystemAdapter());
        $flysystem->write('edi/tmp/2026-12-29-120000-batch-abcd1234.pdf', '%PDF-TMP');

        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($flysystem);

        $locator = new ClaimFileLocator($storageManager);
        $result = $locator->read('2026-12-29-120000-batch-abcd1234.pdf', 'tmp', null, true);

        $this->assertSame('%PDF-TMP', $result['contents'] ?? null);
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
}
