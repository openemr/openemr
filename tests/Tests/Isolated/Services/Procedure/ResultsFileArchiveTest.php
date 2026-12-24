<?php

/**
 * Isolated tests for ResultsFileArchive: where the archive keeps lab results files, and how.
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
use League\Flysystem\Visibility;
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

    /**
     * @return array<string, array{string, string}> the NPI field, then the directory
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function npisThatNeedCleaning(): array
    {
        return [
            'a slash' => ['LAB/CORP', '7-LAB_CORP'],
            'a backslash' => ['LAB' . chr(92) . 'CORP', '7-LAB_CORP'],
            'a tab' => ['LAB' . chr(9) . 'CORP', '7-LAB_CORP'],
            'surrounding whitespace' => [' LABCORP' . chr(10), '7-LABCORP'],
            // U+200B ZERO WIDTH SPACE, in UTF-8
            'a zero-width space' => ['LAB' . chr(0xE2) . chr(0x80) . chr(0x8B) . 'CORP', '7-LAB_CORP'],
            // U+0085 NEXT LINE, in UTF-8
            'a C1 control character' => ['LAB' . chr(0xC2) . chr(0x85) . 'CORP', '7-LAB_CORP'],
            // U+E000, the first private use character, in UTF-8
            'a private use character' => ['LAB' . chr(0xEE) . chr(0x80) . chr(0x80) . 'CORP', '7-LAB_CORP'],
            'a byte that is not UTF-8' => ['LAB' . chr(0xFF) . 'CORP', '7-LAB_CORP'],
            'letters outside ASCII' => ['ÜNÏ', '7-ÜNÏ'],
        ];
    }

    #[DataProvider('npisThatNeedCleaning')]
    public function testProviderDirectoryReplacesWhatCannotBeInAPath(string $npi, string $directory): void
    {
        $this->assertSame($directory, ResultsFileArchive::providerDirectory(7, $npi));

        $this->archive()->save($directory, 'result.hl7', 'MSH|^~&|');
        $this->assertTrue($this->documents->fileExists("procedure_results/$directory/result.hl7"));
    }

    public function testSaveCreatesDirectoriesThatOtherUsersCanRead(): void
    {
        $adapter = new class extends InMemoryFilesystemAdapter {
            public ?Config $config = null;

            public function write(string $path, string $contents, Config $config): void
            {
                $this->config = $config;
                parent::write($path, $contents, $config);
            }
        };
        $this->documents = new Filesystem($adapter);

        $this->archive()->save('7-1234567890', 'result.hl7', 'MSH|^~&|');

        $this->assertSame(Visibility::PUBLIC, $adapter->config?->get(Config::OPTION_DIRECTORY_VISIBILITY));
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
        $thrown = null;
        try {
            $this->archive()->save($directory, $name, 'MSH|^~&|');
        } catch (FilesystemException $e) {
            $thrown = $e;
        }
        $this->assertInstanceOf(FilesystemException::class, $thrown, 'save() wrote a name that is not one path segment');
        $this->assertSame([], $this->documents->listContents('', true)->toArray());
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
