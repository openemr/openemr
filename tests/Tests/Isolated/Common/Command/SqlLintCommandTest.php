<?php

/**
 * Tests openemr:sql-lint end to end against a throwaway project and a stand-in sqruff
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Command;

use OpenEMR\Common\Command\SqlLintCommand;
use OpenEMR\Tests\Isolated\Common\SqlLint\FakeSqruff;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

#[Group('isolated')]
final class SqlLintCommandTest extends TestCase
{
    private const BAD = <<<'PHP'
        <?php
        $sql = <<<'SQL'
            select a
              from bad
            SQL;
        PHP;

    private const FIXED = <<<'PHP'
        <?php
        $sql = <<<'SQL'
            SELECT a
              from good
            SQL;
        PHP;

    private const BROKEN = <<<'PHP'
        <?php
        $sql = <<<'SQL'
            broken
            SQL;
        PHP;

    private Filesystem $filesystem;
    private string $projectDir;
    private string $sqruff;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->projectDir = Path::join(sys_get_temp_dir(), uniqid('sql-lint-', true));
        $this->write('bad.php', self::BAD);
        $this->write('broken.php', self::BROKEN);
        $this->write('fixed.php', self::FIXED);
        $this->write('none.php', "<?php\necho 'SELECT bad';\n");
        $this->write('notes.txt', self::BAD);
        $this->sqruff = FakeSqruff::write(Path::join($this->projectDir, 'bin'));
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->projectDir);
    }

    public function testReportsFindingsAtTheirPhpSourcePosition(): void
    {
        $tester = new CommandTester(new SqlLintCommand());
        $exit = $tester->execute($this->options(['paths' => ['bad.php', './broken.php', 'fixed.php', 'none.php', 'notes.txt', 'gone.php']]));

        self::assertSame(Command::FAILURE, $exit);
        $display = $tester->getDisplay();
        self::assertStringContainsString('bad.php:4:7: error - Bad SQL [LT01]', $display);
        self::assertStringContainsString('broken.php:3:5: error - sqruff cannot parse this SQL: Unparsable section [parse]', $display);
        self::assertStringContainsString('3 SQL nowdocs checked in 3 files: 2 findings.', $display);
        self::assertStringContainsString('give the nowdoc another label such as MYSQL', $display);
    }

    public function testReportsGithubAnnotations(): void
    {
        $tester = new CommandTester(new SqlLintCommand());
        $tester->execute($this->options(['paths' => ['bad.php'], '--format' => 'github']));

        self::assertStringContainsString('::error file=bad.php,line=4,col=7,title=sqruff LT01::Bad SQL', $tester->getDisplay());
        self::assertStringNotContainsString('give the nowdoc another label', $tester->getDisplay());
    }

    public function testEscapesGithubAnnotationProperties(): void
    {
        $this->write('a,b:c%.php', self::BAD);
        $tester = new CommandTester(new SqlLintCommand());
        $tester->execute($this->options(['paths' => ['a,b:c%.php'], '--format' => 'github']));

        self::assertStringContainsString('::error file=a%2Cb%3Ac%25.php,line=4,col=7,title=sqruff LT01::Bad SQL', $tester->getDisplay());
    }

    public function testFindsSqruffRelativeToTheProjectRoot(): void
    {
        $tester = new CommandTester(new SqlLintCommand());
        $tester->execute($this->options(['paths' => ['bad.php'], '--sqruff' => 'bin/sqruff']));

        self::assertStringContainsString('bad.php:4:7: error - Bad SQL [LT01]', $tester->getDisplay());
    }

    public function testFixRewritesTheNowdocsAndReportsWhatIsLeft(): void
    {
        $tester = new CommandTester(new SqlLintCommand());
        $exit = $tester->execute(
            $this->options(['paths' => [Path::join($this->projectDir, 'bad.php'), 'fixed.php'], '--fix' => true]),
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE],
        );

        self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        self::assertSame(self::FIXED, $this->filesystem->readFile(Path::join($this->projectDir, 'bad.php')));
        self::assertStringContainsString('Formatted the SQL nowdocs in bad.php', $tester->getDisplay());
        self::assertStringNotContainsString('in fixed.php', $tester->getDisplay());
        self::assertStringContainsString('2 SQL nowdocs checked in 2 files: 0 findings.', $tester->getDisplay());
    }

    public function testAllAndChangedSinceReadFromGit(): void
    {
        $this->git('init', '--quiet');
        $this->git('add', 'fixed.php');
        $this->git('commit', '--quiet', '-m', 'base');
        $this->git('branch', 'base');
        $this->git('add', 'bad.php', 'none.php');
        $this->git('commit', '--quiet', '-m', 'more');

        $tester = new CommandTester(new SqlLintCommand());
        $tester->execute($this->options(['--all' => true]));
        self::assertStringContainsString('2 SQL nowdocs checked in 2 files: 1 findings.', $tester->getDisplay());

        $tester->execute($this->options(['--changed-since' => 'base']));
        self::assertStringContainsString('1 SQL nowdocs checked in 1 files: 1 findings.', $tester->getDisplay());
    }

    public function testRequiresExactlyOneWayToChooseFiles(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Give exactly one of');
        (new CommandTester(new SqlLintCommand()))->execute($this->options(['paths' => ['bad.php'], '--all' => true]));
    }

    public function testRejectsAnUnknownFormat(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('--format must be one of');
        (new CommandTester(new SqlLintCommand()))->execute($this->options(['paths' => ['bad.php'], '--format' => 'sarif']));
    }

    public function testRejectsEmptyOptionValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('--sqruff needs a value.');
        (new CommandTester(new SqlLintCommand()))->execute($this->options(['paths' => ['bad.php'], '--sqruff' => '']));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function options(array $options): array
    {
        return [...$options, '--project-dir' => $this->projectDir, '--sqruff' => $options['--sqruff'] ?? $this->sqruff];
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
