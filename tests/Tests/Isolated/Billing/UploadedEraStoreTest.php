<?php

/**
 * Isolated tests for UploadedEraStore, against in-memory documents storage.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use OpenEMR\Billing\UploadedEraStore;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class UploadedEraStoreTest extends TestCase
{
    private const NAME = '20260101_42_60054';
    private const ERA = 'era/' . self::NAME . '.edi';
    private const REPORT = 'era/' . self::NAME . '.html';
    private const HISTORY = 'edi/history/f835/' . self::NAME . '.835';

    private Filesystem $documents;
    private UploadedEraStore $store;
    private bool $translationDisabled;

    protected function setUp(): void
    {
        // xl() reads the translation tables unless it is off.
        $this->translationDisabled = OEGlobalsBag::getInstance()->getBoolean('disable_translation');
        OEGlobalsBag::getInstance()->set('disable_translation', true);
        $this->documents = new Filesystem(new InMemoryFilesystemAdapter());
        $this->store = new UploadedEraStore($this->documents, new NullLogger());
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('disable_translation', $this->translationDisabled);
    }

    #[Test]
    public function storesTheEraWithItsEdiHistoryCopy(): void
    {
        $this->documents->createDirectory('edi/history/f835');

        $outcome = $this->store->store(self::NAME, 'the 835');

        $this->assertTrue($outcome->stored);
        $this->assertSame('', $outcome->message);
        $this->assertSame('the 835', $this->documents->read(self::ERA));
        $this->assertSame(Visibility::PRIVATE, $this->documents->visibility(self::ERA));
        $this->assertSame('the 835', $this->documents->read(self::HISTORY));
        $this->assertSame([self::HISTORY, self::ERA], self::files($this->documents));
    }

    #[Test]
    public function makesNoHistoryCopyWhenTheSiteHasNoHistoryFolder(): void
    {
        $outcome = $this->store->store(self::NAME, 'the 835');

        $this->assertTrue($outcome->stored);
        $this->assertSame('', $outcome->message);
        $this->assertTrue($this->documents->fileExists(self::ERA));
        $this->assertFalse($this->documents->fileExists(self::HISTORY));
    }

    #[Test]
    public function refusesANameThatIsNotSafe(): void
    {
        $outcome = $this->store->store('20260101_42_../../x', 'the 835');

        $this->assertFalse($outcome->stored);
        $this->assertSame('Invalid ERA file name. ', $outcome->message);
        $this->assertSame([], $this->documents->listContents('', true)->toArray());
    }

    #[Test]
    public function replacesAnEarlierUploadAndSaysItWasNotProcessed(): void
    {
        $this->documents->write(self::ERA, 'earlier');

        $outcome = $this->store->store(self::NAME, 'the 835');

        $this->assertTrue($outcome->stored);
        $this->assertSame('Warning: Set ' . self::NAME . ' was already uploaded but not yet processed. ', $outcome->message);
        $this->assertSame('the 835', $this->documents->read(self::ERA));
    }

    #[Test]
    public function saysAnEarlierUploadWasProcessed(): void
    {
        $this->documents->write(self::ERA, 'earlier');
        $this->documents->write(self::REPORT, 'posting report');

        $outcome = $this->store->store(self::NAME, 'the 835');

        $this->assertTrue($outcome->stored);
        $this->assertSame('Warning: Set ' . self::NAME . ' was already uploaded and processed. ', $outcome->message);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function savingSteps(): array
    {
        return [
            'writing the file' => ['write'],
            'putting it in place' => ['move'],
        ];
    }

    #[Test]
    #[DataProvider('savingSteps')]
    public function aFailedSaveLeavesTheEarlierUploadAlone(string $failingStep): void
    {
        $documents = new Filesystem(self::adapterFailingTo($failingStep));
        $documents->write(self::ERA, 'earlier');

        $outcome = (new UploadedEraStore($documents, new NullLogger()))->store(self::NAME, 'the 835');

        $this->assertFalse($outcome->stored);
        $this->assertStringEndsWith('Unable to save the ERA file. ', $outcome->message);
        $this->assertSame('earlier', $documents->read(self::ERA));
        $this->assertSame([self::ERA], self::files($documents));
    }

    #[Test]
    public function logsAPartlySavedEraItCannotRemove(): void
    {
        $documents = new Filesystem(self::adapterFailingTo('move', 'delete'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $logger->expects($this->once())->method('warning');

        $outcome = (new UploadedEraStore($documents, $logger))->store(self::NAME, 'the 835');

        $this->assertFalse($outcome->stored);
        $this->assertSame('Unable to save the ERA file. ', $outcome->message);
    }

    #[Test]
    public function reportsAndLogsStorageThatCannotBeRead(): void
    {
        $failure = UnableToCheckExistence::forLocation(self::ERA);
        $documents = $this->createStub(FilesystemOperator::class);
        $documents->method('fileExists')->willThrowException($failure);

        $outcome = (new UploadedEraStore($documents, $this->loggerExpecting($failure)))->store(self::NAME, 'the 835');

        $this->assertFalse($outcome->stored);
        $this->assertSame('Unable to save the ERA file. ', $outcome->message);
    }

    #[Test]
    public function keepsTheEraWhenOnlyItsHistoryCopyFails(): void
    {
        $failure = UnableToCopyFile::fromLocationTo(self::ERA, self::HISTORY);
        $documents = $this->createStub(FilesystemOperator::class);
        $documents->method('fileExists')->willReturn(false);
        $documents->method('directoryExists')->willReturn(true);
        $documents->method('copy')->willThrowException($failure);

        $outcome = (new UploadedEraStore($documents, $this->loggerExpecting($failure)))->store(self::NAME, 'the 835');

        $this->assertTrue($outcome->stored);
        $this->assertSame('Unable to copy the ERA file to EDI history. ', $outcome->message);
    }

    /**
     * @return list<string>
     */
    private static function files(Filesystem $documents): array
    {
        $paths = $documents->listContents('', Filesystem::LIST_DEEP)
            ->filter(static fn (StorageAttributes $entry): bool => $entry->isFile())
            ->map(static fn (StorageAttributes $entry): string => $entry->path())
            ->toArray();
        sort($paths);
        return $paths;
    }

    /**
     * Storage that fails the named steps for a file still being saved. A failed write leaves part of the file behind.
     */
    private static function adapterFailingTo(string ...$steps): InMemoryFilesystemAdapter
    {
        return new class (array_values($steps)) extends InMemoryFilesystemAdapter {
            /**
             * @param list<string> $failing
             */
            public function __construct(private readonly array $failing)
            {
                parent::__construct();
            }

            public function write(string $path, string $contents, Config $config): void
            {
                if (str_ends_with($path, '.part') && in_array('write', $this->failing, true)) {
                    parent::write($path, substr($contents, 0, 3), $config);
                    throw UnableToWriteFile::atLocation($path);
                }
                parent::write($path, $contents, $config);
            }

            public function move(string $source, string $destination, Config $config): void
            {
                if (in_array('move', $this->failing, true)) {
                    throw UnableToMoveFile::fromLocationTo($source, $destination);
                }
                parent::move($source, $destination, $config);
            }

            public function delete(string $path): void
            {
                if (in_array('delete', $this->failing, true)) {
                    throw UnableToDeleteFile::atLocation($path);
                }
                parent::delete($path);
            }
        };
    }

    private function loggerExpecting(\Throwable $failure): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->anything(), ['exception' => $failure]);
        return $logger;
    }
}
