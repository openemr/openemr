<?php

/**
 * Isolated tests for ResultsFileArchive: where lab results files are kept, and how.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services\Procedure;

use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Services\Procedure\ResultsFileArchive;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ResultsFileArchiveTest extends TestCase
{
    private Filesystem $documents;

    protected function setUp(): void
    {
        $this->documents = new Filesystem(new InMemoryFilesystemAdapter());
    }

    private function archive(): ResultsFileArchive
    {
        $crypto = $this->createStub(CryptoInterface::class);
        $crypto->method('encryptForFilesystem')->willReturnCallback(
            static fn(?string $value): string => 'encrypted:' . $value,
        );
        return new ResultsFileArchive($this->documents, $crypto);
    }

    public function testProviderDirectoryJoinsIdAndNpi(): void
    {
        $this->assertSame('7-1234567890', ResultsFileArchive::providerDirectory(7, '1234567890'));
    }

    public function testPathIsUnderProcedureResults(): void
    {
        $this->assertSame(
            'procedure_results/7-1234567890/result.hl7',
            $this->archive()->path('7-1234567890', 'result.hl7'),
        );
    }

    public function testSaveWritesTheEncryptedFile(): void
    {
        $this->archive()->save('7-1234567890', 'result.hl7', 'MSH|^~&|');

        $this->assertSame(
            'encrypted:MSH|^~&|',
            $this->documents->read('procedure_results/7-1234567890/result.hl7'),
        );
    }

    public function testSaveWritesOverAnEarlierCopy(): void
    {
        $archive = $this->archive();
        $archive->save('7-1234567890', 'result.hl7', 'first');
        $archive->save('7-1234567890', 'result.hl7', 'second');

        $this->assertSame('encrypted:second', $this->documents->read('procedure_results/7-1234567890/result.hl7'));
    }

    public function testSaveKeepsARejectedCopyBesideTheFile(): void
    {
        $archive = $this->archive();
        $archive->save('7-1234567890', 'result.hl7', 'MSH|^~&|');
        $archive->save('7-1234567890', 'result.hl7.rejected', 'MSH|^~&|');

        $this->assertTrue($this->documents->fileExists('procedure_results/7-1234567890/result.hl7'));
        $this->assertTrue($this->documents->fileExists('procedure_results/7-1234567890/result.hl7.rejected'));
    }

    /**
     * @return array<string, array{string, string}> the directory, then the name
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function namesThatAreNotOneSegment(): array
    {
        return [
            'an empty name' => ['7-1234567890', ''],
            'a dot' => ['7-1234567890', '.'],
            'two dots' => ['7-1234567890', '..'],
            'a slash' => ['7-1234567890', 'a/result.hl7'],
            'a climb into another provider' => ['7-1234567890', 'x/../../8-OTHER/result.hl7'],
            'a climb with backslashes' => ['7-1234567890', 'a' . chr(92) . '..' . chr(92) . '..' . chr(92) . 'outside.hl7'],
            'an empty directory' => ['', 'result.hl7'],
            'two dots as the directory' => ['..', 'result.hl7'],
        ];
    }

    #[DataProvider('namesThatAreNotOneSegment')]
    public function testSaveRefusesANameThatIsNotOneSegment(string $directory, string $name): void
    {
        try {
            $this->archive()->save($directory, $name, 'MSH|^~&|');
            $this->fail('save() wrote a name that is not one path segment');
        } catch (FilesystemException) {
            $this->assertSame([], $this->documents->listContents('', true)->toArray());
        }
    }

    public function testSaveThrowsWhenTheWriteFails(): void
    {
        $adapter = new class extends InMemoryFilesystemAdapter {
            public function write(string $path, string $contents, Config $config): void
            {
                throw UnableToWriteFile::atLocation($path, 'disk full');
            }
        };
        $this->documents = new Filesystem($adapter);

        $this->expectException(FilesystemException::class);
        $this->archive()->save('7-1234567890', 'result.hl7', 'MSH|^~&|');
    }
}
