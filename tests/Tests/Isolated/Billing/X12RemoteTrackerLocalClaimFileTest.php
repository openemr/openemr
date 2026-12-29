<?php

/**
 * A claim file is found in the partner's local directory whether or not the
 * directory was saved with a trailing slash.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToReadFile;
use OpenEMR\Billing\BillingProcessor\X12RemoteTracker;
use OpenEMR\Services\Storage\Location;
use OpenEMR\Services\Storage\ManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class X12RemoteTrackerLocalClaimFileTest extends TestCase
{
    private const FILENAME = '2026-12-28-080000-batch.txt';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/x12-local-claim-file-' . bin2hex(random_bytes(6));
        (new Filesystem())->dumpFile($this->root . '/partner/' . self::FILENAME, 'ISA');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function directoryProvider(): array
    {
        return [
            'no trailing slash' => ['/partner'],
            'a trailing slash' => ['/partner/'],
        ];
    }

    #[DataProvider('directoryProvider')]
    public function testTheFileIsFoundInThePartnerDirectory(string $directory): void
    {
        $this->assertSame(
            $this->root . '/partner/' . self::FILENAME,
            X12RemoteTracker::localClaimFile([
                'x12_sftp_local_dir' => $this->root . $directory,
                'x12_filename' => self::FILENAME,
            ])
        );
    }

    public function testAFileMissingFromThePartnerDirectoryIsLookedForInTheSiteEdiDirectory(): void
    {
        $file = X12RemoteTracker::localClaimFile([
            'x12_sftp_local_dir' => $this->root . '/partner',
            'x12_filename' => 'missing.txt',
        ]);

        $this->assertStringEndsWith('/documents/edi/missing.txt', $file);
        $this->assertStringNotContainsString($this->root, $file);
    }

    public function testReadClaimFileContentsReadsSharedStorageFirst(): void
    {
        $flysystem = new Flysystem(new InMemoryFilesystemAdapter());
        $flysystem->write('edi/' . self::FILENAME, 'SHARED-CONTENT');

        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($flysystem);

        $contents = X12RemoteTracker::readClaimFileContents([
            'x12_sftp_local_dir' => $this->root . '/partner',
            'x12_filename' => self::FILENAME,
        ], $storageManager);

        $this->assertSame('SHARED-CONTENT', $contents);
    }

    public function testReadClaimFileContentsFallsBackToPartnerDirectory(): void
    {
        $flysystem = new Flysystem(new InMemoryFilesystemAdapter());
        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($flysystem);

        $contents = X12RemoteTracker::readClaimFileContents([
            'x12_sftp_local_dir' => $this->root . '/partner',
            'x12_filename' => self::FILENAME,
        ], $storageManager);

        $this->assertSame('ISA', $contents);
    }

    public function testReadClaimFileContentsReturnsNullWhenMissingEverywhere(): void
    {
        $flysystem = new Flysystem(new InMemoryFilesystemAdapter());
        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($flysystem);

        $contents = X12RemoteTracker::readClaimFileContents([
            'x12_sftp_local_dir' => $this->root . '/partner',
            'x12_filename' => 'missing.txt',
        ], $storageManager);

        $this->assertNull($contents);
    }

    public function testReadClaimFileContentsFallsBackToPartnerDirectoryWhenSharedStorageReadFails(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->with('edi/' . self::FILENAME)->willReturn(true);
        $filesystem->method('read')->with('edi/' . self::FILENAME)->willThrowException(UnableToReadFile::fromLocation('edi/' . self::FILENAME));

        $storageManager = $this->createMock(ManagerInterface::class);
        $storageManager->method('getStorage')
            ->with(Location::Documents)
            ->willReturn($filesystem);

        $contents = X12RemoteTracker::readClaimFileContents([
            'x12_sftp_local_dir' => $this->root . '/partner',
            'x12_filename' => self::FILENAME,
        ], $storageManager);

        $this->assertSame('ISA', $contents);
    }
}
