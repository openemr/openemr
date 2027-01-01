<?php

/**
 * Tests the archive a patient report uses for PDFs it cannot print.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Documents;

use OpenEMR\Documents\ReportArchive;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\PhpProcess;

class ReportArchiveTest extends TestCase
{
    private Filesystem $filesystem;
    private string $directory;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->directory = sys_get_temp_dir() . '/report-archive-' . bin2hex(random_bytes(8));
        $this->filesystem->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->directory);
    }

    public function testKeepsEveryFileAdded(): void
    {
        $archive = $this->archive();
        $archive->add('scan.pdf', 'first');
        $archive->add('report.pdf', 'second');

        self::assertSame(['scan.pdf' => 'first', 'report.pdf' => 'second'], self::contents($archive));
    }

    public function testFilesWithTheSameNameAreAllKept(): void
    {
        $archive = $this->archive();
        $archive->add('scan.pdf', 'first');
        $archive->add('scan.pdf', 'second');
        $archive->add('Scan.pdf', 'third');

        self::assertSame(['scan.pdf' => 'first', '2-scan.pdf' => 'second', '3-Scan.pdf' => 'third'], self::contents($archive));
    }

    public function testNamesThatDifferOnlyInTheCaseOfAnAccentedLetterAreAllKept(): void
    {
        $archive = $this->archive();
        $archive->add('Ärzte.pdf', 'first');
        $archive->add('ärzte.pdf', 'second');

        self::assertSame(['Ärzte.pdf' => 'first', '2-ärzte.pdf' => 'second'], self::contents($archive));
    }

    public function testNamesCannotPointOutsideTheFolderTheyAreUnpackedIn(): void
    {
        $archive = $this->archive();
        $archive->add('../a\\b:c.pdf', 'first');

        self::assertSame(['.._a_b_c.pdf' => 'first'], self::contents($archive));
    }

    public function testNamesThatDifferOnlyAfterANulAreAllKept(): void
    {
        $archive = $this->archive();
        $archive->add('scan' . chr(0) . 'a.pdf', 'first');
        $archive->add('scan' . chr(0) . 'b.pdf', 'second');

        self::assertSame(['scan_a.pdf' => 'first', 'scan_b.pdf' => 'second'], self::contents($archive));
    }

    public function testArchivesDoNotShareFiles(): void
    {
        $first = $this->archive();
        $first->add('first.pdf', 'first');
        $second = $this->archive();
        $second->add('second.pdf', 'second');

        self::assertSame(['second.pdf' => 'second'], self::contents($second));
    }

    public function testAFileThatCannotBeAddedIsAnError(): void
    {
        $archive = $this->archive();
        $archive->add('scan.pdf', 'first');
        $this->filesystem->dumpFile($archive->path, 'not a ZIP');

        $this->expectException(\RuntimeException::class);
        $archive->add('report.pdf', 'second');
    }

    public function testRemoveDeletesTheFile(): void
    {
        $archive = $this->archive();
        $archive->add('scan.pdf', 'first');
        $archive->remove();

        self::assertSame(0, $this->filesLeft());
    }

    #[DataProvider('requestEndings')]
    public function testNothingIsLeftWhenTheRequestEndsEarly(string $ending): void
    {
        $process = new PhpProcess(sprintf(
            <<<'PHP'
            <?php
            require %s;
            $archive = new OpenEMR\Documents\ReportArchive(%s, new Symfony\Component\Filesystem\Filesystem());
            $archive->add('scan.pdf', 'first');
            echo is_file($archive->path) ? 'staged' : 'missing';
            %s
            PHP,
            var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true),
            var_export($this->directory, true),
            $ending,
        ));
        $process->run();

        self::assertStringContainsString('staged', $process->getOutput());
        self::assertSame(0, $this->filesLeft());
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function requestEndings(): array
    {
        return [
            'return' => ['return;'],
            'exit' => ['exit(1);'],
            'uncaught exception' => ["throw new RuntimeException('stop');"],
            'out of memory' => ["ini_set('memory_limit', '16M'); str_repeat('x', 64 * 1024 * 1024);"],
        ];
    }

    private function archive(): ReportArchive
    {
        return new ReportArchive($this->directory, $this->filesystem);
    }

    private function filesLeft(): int
    {
        return (new Finder())->files()->in($this->directory)->count();
    }

    /** @return array<string, string> */
    private static function contents(ReportArchive $archive): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($archive->path));
        $contents = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            $content = $zip->getFromIndex($index);
            self::assertIsString($name);
            self::assertIsString($content);
            $contents[$name] = $content;
        }
        $zip->close();

        return $contents;
    }
}
