<?php

/**
 * Regression coverage for manual upload archiving and its optional EDI History copy.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\ManualEraArchive;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ManualEraArchiveTest extends TestCase
{
    private const string NAME = '20261020_42_PAYER';
    private string $directory;
    private string $upload;
    private string $archive;
    private string $history;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/era-archive-' . bin2hex(random_bytes(12));
        mkdir($this->directory . '/era', 0700, true);
        $this->upload = $this->directory . '/upload';
        $this->archive = $this->directory . '/era/' . self::NAME . '.edi';
        $this->history = $this->directory . '/edi/history/f835/' . self::NAME . '.835';
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testIncompleteReplacementPreservesBothOriginalsAndProcessedReport(): void
    {
        mkdir(dirname($this->history), 0700, true);
        file_put_contents($this->upload, 'original bytes');
        self::assertSame(ManualEraArchive::NewUpload, $this->store(''));
        $report = $this->directory . '/era/' . self::NAME . '.html';
        file_put_contents($report, 'previously processed');
        file_put_contents($this->upload, 'incomplete replacement');
        self::assertSame(ManualEraArchive::Incomplete, $this->store('Premature end of ERA file'));
        self::assertStringEqualsFile($this->archive, 'original bytes');
        self::assertStringEqualsFile($this->history, 'original bytes');

        file_put_contents($this->upload, 'complete replacement');
        self::assertSame(ManualEraArchive::PreviouslyProcessed, $this->store(''));
        self::assertStringEqualsFile($this->archive, 'complete replacement');
        self::assertStringEqualsFile($this->history, 'complete replacement');
        self::assertStringEqualsFile($report, 'previously processed');
    }

    public function testIncompleteFirstUploadCreatesNeitherArchive(): void
    {
        mkdir(dirname($this->history), 0700, true);
        file_put_contents($this->upload, 'partial');
        foreach ([null, 'Premature end of ERA file'] as $result) {
            self::assertSame(ManualEraArchive::Incomplete, $this->store($result));
            self::assertFileDoesNotExist($this->archive);
            self::assertFileDoesNotExist($this->history);
        }
    }

    public function testCompleteReplacementWhenHistoryIsDisabled(): void
    {
        file_put_contents($this->upload, 'first upload');
        self::assertSame(ManualEraArchive::InvalidName, ManualEraArchive::store('', $this->upload, $this->directory, ''));
        self::assertSame(ManualEraArchive::NewUpload, $this->store(''));
        file_put_contents($this->upload, 'corrected');
        self::assertSame(ManualEraArchive::PreviouslyUploaded, $this->store(''));
        self::assertStringEqualsFile($this->archive, 'corrected');
        self::assertDirectoryDoesNotExist(dirname($this->history));
    }

    private function store(?string $result): ManualEraArchive
    {
        return ManualEraArchive::store($result, $this->upload, $this->directory, self::NAME);
    }
}
