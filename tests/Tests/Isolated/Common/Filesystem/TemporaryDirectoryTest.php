<?php

/**
 * Tests for TemporaryDirectory
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Filesystem;

use Composer\Pcre\Preg;
use OpenEMR\Common\Filesystem\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\PhpProcess;

final class TemporaryDirectoryTest extends TestCase
{
    #[Test]
    public function givesEachCallerItsOwnDirectory(): void
    {
        $first = TemporaryDirectory::create('openemr_test_');
        $second = TemporaryDirectory::create('openemr_test_');

        self::assertNotSame($first->path, $second->path);
        self::assertDirectoryExists($first->path);
        self::assertDirectoryExists($second->path);
        self::assertStringStartsWith('openemr_test_', basename($first->path));

        $first->remove();
        self::assertDirectoryDoesNotExist($first->path);
        self::assertDirectoryExists($second->path);
        $second->remove();
    }

    #[Test]
    public function opensOnlyForItsOwner(): void
    {
        $directory = TemporaryDirectory::create('openemr_test_');
        $subdirectory = $directory->makeSubdirectory('reports');

        self::assertSame($directory->path . DIRECTORY_SEPARATOR . 'reports', $subdirectory);
        self::assertSame(0700, fileperms($directory->path) & 0777);
        self::assertSame(0700, fileperms($subdirectory) & 0777);

        $directory->remove();
    }

    #[Test]
    public function removesEverythingInIt(): void
    {
        $directory = TemporaryDirectory::create('openemr_test_');
        (new Filesystem())->dumpFile($directory->makeSubdirectory('reports') . '/report.xml', '<report/>');

        $directory->remove();
        $directory->remove();

        self::assertDirectoryDoesNotExist($directory->path);
    }

    #[Test]
    public function removesOneSubdirectoryAndKeepsTheRest(): void
    {
        $directory = TemporaryDirectory::create('openemr_test_');
        $files = new Filesystem();
        $files->dumpFile($directory->makeSubdirectory('reports') . '/report.xml', '<report/>');
        $files->dumpFile($directory->path . '/reports.zip', 'zip');

        $directory->removeSubdirectory('reports');

        self::assertDirectoryDoesNotExist($directory->path . '/reports');
        self::assertFileExists($directory->path . '/reports.zip');
        $directory->remove();
    }

    #[Test]
    #[DataProvider('endingProvider')]
    public function isGoneHoweverTheRequestEnds(string $ending): void
    {
        $autoload = var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true);
        $process = new PhpProcess(<<<PHP
            <?php
            require {$autoload};
            \$directory = OpenEMR\Common\Filesystem\TemporaryDirectory::create('openemr_test_');
            file_put_contents(\$directory->makeSubdirectory('reports') . '/report.xml', '<report/>');
            echo is_file(\$directory->path . '/reports/report.xml') ? \$directory->path : '';
            try {
                {$ending}
            } finally {
                unset(\$directory);
            }
            PHP);
        $process->run();

        self::assertTrue(Preg::isMatch('#\S*/openemr_test_[0-9a-f]{32}#', $process->getOutput(), $matches));
        self::assertDirectoryDoesNotExist($matches[0]);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function endingProvider(): array
    {
        return [
            'normally' => [''],
            'with exit' => ['exit;'],
            'with an exception' => ["throw new RuntimeException('stopped');"],
            'at the memory limit' => ["ini_set('memory_limit', '16M'); str_repeat('x', 64 * 1024 * 1024);"],
        ];
    }
}
