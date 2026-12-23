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

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use OpenEMR\Billing\UploadedEraStore;
use OpenEMR\Core\OEGlobalsBag;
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

    #[Test]
    public function reportsAndLogsAnEraThatCannotBeWritten(): void
    {
        $failure = UnableToWriteFile::atLocation(self::ERA);
        $documents = $this->createStub(FilesystemOperator::class);
        $documents->method('fileExists')->willReturn(false);
        $documents->method('write')->willThrowException($failure);

        $outcome = (new UploadedEraStore($documents, $this->loggerExpecting($failure)))->store(self::NAME, 'the 835');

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
        $failure = UnableToWriteFile::atLocation(self::HISTORY);
        $documents = $this->createStub(FilesystemOperator::class);
        $documents->method('fileExists')->willReturn(false);
        $documents->method('directoryExists')->willReturn(true);
        $documents->method('write')->willReturnCallback(static function (string $path) use ($failure): void {
            if ($path === self::HISTORY) {
                throw $failure;
            }
        });

        $outcome = (new UploadedEraStore($documents, $this->loggerExpecting($failure)))->store(self::NAME, 'the 835');

        $this->assertTrue($outcome->stored);
        $this->assertSame('Unable to copy the ERA file to EDI history. ', $outcome->message);
    }

    private function loggerExpecting(\Throwable $failure): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->anything(), ['exception' => $failure]);
        return $logger;
    }
}
