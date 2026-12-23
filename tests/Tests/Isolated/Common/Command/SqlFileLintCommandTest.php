<?php

/**
 * Tests openemr:sql-file-lint end to end against a throwaway repository and a stand-in sqruff
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command;

use OpenEMR\Common\Command\SqlFileLintCommand;
use OpenEMR\Tests\Isolated\Common\SqlLint\FakeSqruff;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

#[Group('isolated')]
final class SqlFileLintCommandTest extends TestCase
{
    // The stand-in sqruff reports LT01 on line 2 of any file containing "bad".
    private const BAD = "SELECT a\nFROM bad;\n";

    private Filesystem $filesystem;
    private string $projectDir;
    private string $sqruff;

    protected function setUp(): void
    {
        // A prek run sets this; the tests start without it.
        putenv('PRE_COMMIT_FROM_REF');
        $this->filesystem = new Filesystem();
        $this->projectDir = Path::join(sys_get_temp_dir(), uniqid('sql-file-lint-', true));
        $this->write('sql/bad.sql', self::BAD);
        $this->sqruff = FakeSqruff::write(Path::join($this->projectDir, 'bin'));
        $this->git('init', '--quiet');
        $this->git('add', 'sql');
        $this->git('commit', '--quiet', '-m', 'base');
        $this->git('branch', 'base');
    }

    protected function tearDown(): void
    {
        putenv('PRE_COMMIT_FROM_REF');
        $this->filesystem->remove($this->projectDir);
    }

    public function testAllLinesReportsEveryFinding(): void
    {
        $tester = new CommandTester(new SqlFileLintCommand());
        $exit = $tester->execute($this->options(['paths' => ['sql/bad.sql', 'notes.txt', 'sql/gone.sql'], '--all-lines' => true]));

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('sql/bad.sql:2:3: error - Bad SQL [LT01]', $tester->getDisplay());
        self::assertStringContainsString('1 SQL files checked: 1 findings in all lines, 0 warnings.', $tester->getDisplay());
    }

    public function testIgnoresFindingsOnUnchangedLines(): void
    {
        $this->write('sql/bad.sql', "SELECT b\nFROM bad;\n");
        $tester = new CommandTester(new SqlFileLintCommand());
        $exit = $tester->execute($this->options(['paths' => ['sql/bad.sql']]));

        self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        self::assertStringContainsString('1 SQL files checked: 0 findings on changed lines, 0 warnings.', $tester->getDisplay());
    }

    public function testReportsFindingsOnChangedLines(): void
    {
        $this->write('sql/bad.sql', "SELECT a\nFROM bad, worse;\n");
        $tester = new CommandTester(new SqlFileLintCommand());
        $exit = $tester->execute($this->options(['paths' => [Path::join($this->projectDir, 'sql/bad.sql')]]));

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('sql/bad.sql:2:3: error - Bad SQL [LT01]', $tester->getDisplay());
        self::assertStringContainsString('Fix these lines by hand', $tester->getDisplay());
    }

    public function testCountsEveryLineOfANewFileAsChanged(): void
    {
        $this->write('sql/new.sql', self::BAD);
        $tester = new CommandTester(new SqlFileLintCommand());
        $tester->execute($this->options(['paths' => ['sql/new.sql']]));

        self::assertStringContainsString('sql/new.sql:2:3: error - Bad SQL [LT01]', $tester->getDisplay());
    }

    public function testMeasuresFromTheMergeBaseOfTheGivenRef(): void
    {
        $this->write('sql/bad.sql', "SELECT a\nFROM bad, worse;\n");
        $this->git('commit', '--quiet', '-am', 'change');

        $tester = new CommandTester(new SqlFileLintCommand());
        $tester->execute($this->options(['paths' => ['sql/bad.sql']]));
        self::assertStringContainsString('0 findings on changed lines', $tester->getDisplay());

        $tester->execute($this->options(['paths' => ['sql/bad.sql'], '--changed-since' => 'base']));
        self::assertStringContainsString('1 findings on changed lines', $tester->getDisplay());
    }

    public function testTakesTheRefFromPrek(): void
    {
        $this->write('sql/bad.sql', "SELECT a\nFROM bad, worse;\n");
        $this->git('commit', '--quiet', '-am', 'change');
        putenv('PRE_COMMIT_FROM_REF=base');

        $tester = new CommandTester(new SqlFileLintCommand());
        $tester->execute($this->options(['paths' => ['sql/bad.sql']]));

        self::assertStringContainsString('1 findings on changed lines', $tester->getDisplay());
    }

    public function testWarnsWithoutFailingOnSqlItCannotParse(): void
    {
        $this->write('sql/broken.sql', "broken\n");
        $this->git('add', 'sql/broken.sql');
        $this->git('commit', '--quiet', '-m', 'broken');
        $tester = new CommandTester(new SqlFileLintCommand());
        $exit = $tester->execute($this->options(['paths' => ['sql/broken.sql'], '--format' => 'github']));

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString(
            '::warning file=sql/broken.sql,line=1,col=1,title=sqruff parse::sqruff cannot parse this SQL: Unparsable section',
            $tester->getDisplay(),
        );
        self::assertStringContainsString('0 findings on changed lines, 1 warnings.', $tester->getDisplay());
    }

    public function testRejectsAnUnknownFormat(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('--format must be one of');
        (new CommandTester(new SqlFileLintCommand()))->execute($this->options(['paths' => ['sql/bad.sql'], '--format' => 'sarif']));
    }

    public function testRejectsEmptyOptionValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('--config needs a value.');
        (new CommandTester(new SqlFileLintCommand()))->execute($this->options(['paths' => ['sql/bad.sql'], '--config' => '']));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function options(array $options): array
    {
        return [...$options, '--project-dir' => $this->projectDir, '--sqruff' => $this->sqruff];
    }

    private function write(string $path, string $contents): void
    {
        $this->filesystem->dumpFile(Path::join($this->projectDir, $path), $contents);
    }

    private function git(string ...$arguments): void
    {
        $command = ['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', ...$arguments];
        (new Process($command, $this->projectDir))->mustRun();
    }
}
