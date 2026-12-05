<?php

/**
 * Lints and formats the SQL in nowdocs tagged SQL with sqruff
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Command;

use OpenEMR\Common\LicenseHeaders\GitFileLister;
use OpenEMR\Common\SqlLint\NowdocFinder;
use OpenEMR\Common\SqlLint\NowdocRewriter;
use OpenEMR\Common\SqlLint\SqlNowdoc;
use OpenEMR\Common\SqlLint\Sqruff;
use OpenEMR\Common\SqlLint\Violation;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Webmozart\Assert\Assert;

#[AsCommand(
    name: 'openemr:sql-lint',
    description: 'Lint and format the SQL in nowdocs tagged SQL with sqruff'
)]
final class SqlLintCommand extends Command
{
    private const FORMATS = ['text', 'github'];

    public function __construct(
        private readonly Filesystem $filesystem = new Filesystem(),
        private readonly NowdocFinder $finder = new NowdocFinder(),
        private readonly NowdocRewriter $rewriter = new NowdocRewriter(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('paths', InputArgument::IS_ARRAY, 'PHP files to check, relative to the project root')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Check every PHP file git tracks')
            ->addOption('changed-since', null, InputOption::VALUE_REQUIRED, 'Check the files changed between the merge base of this ref and HEAD')
            ->addOption('fix', null, InputOption::VALUE_NONE, 'Rewrite the nowdocs as sqruff formats them, then report what is left')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Report as text, or as github workflow annotations', 'text')
            ->addOption('sqruff', null, InputOption::VALUE_REQUIRED, 'The sqruff executable: a name to look up on PATH, or a path relative to the project root', 'sqruff')
            ->addOption('config', null, InputOption::VALUE_REQUIRED, 'sqruff configuration file, relative to the project root', '.sqruff')
            ->addOption('project-dir', null, InputOption::VALUE_REQUIRED, 'Project root', dirname(__DIR__, 3))
            ->setHelp(<<<'HELP'
                Checks the SQL in every nowdoc whose label is SQL (<<<'SQL') against the
                sqruff configuration. Nowdocs are the only strings checked, because PHP never
                interpolates them, so the body is the whole statement that runs.

                Valid MySQL that sqruff cannot parse, and text that is not MySQL, belongs in
                a nowdoc with another label, such as MYSQL, SQLITE, or SQL_UPGRADE.

                Run with --skip-globals; the command needs no database.

                Examples:
                  <info>php bin/console --skip-globals %command.name% src/Foo.php</info>
                  <info>php bin/console --skip-globals %command.name% --fix src/Foo.php</info>
                  <info>php bin/console --skip-globals %command.name% --all</info>
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $projectDir = $this->stringOption($input, 'project-dir');
        $format = $this->stringOption($input, 'format');
        Assert::oneOf($format, self::FORMATS, '--format must be one of: %2$s.');
        $binary = $this->stringOption($input, 'sqruff');
        $sqruff = new Sqruff(
            str_contains($binary, '/') ? Path::makeAbsolute($binary, $projectDir) : $binary,
            Path::makeAbsolute($this->stringOption($input, 'config'), $projectDir),
        );
        $found = [];
        foreach ($this->selectPaths($input, new GitFileLister($projectDir), $projectDir) as $path) {
            $absolute = Path::join($projectDir, $path);
            if (Path::getExtension($path, true) !== 'php' || !is_file($absolute)) {
                continue;
            }
            $source = $this->filesystem->readFile($absolute);
            $nowdocs = str_contains($source, '<<<') ? $this->finder->find($source) : [];
            if ($nowdocs !== []) {
                $found[$path] = $nowdocs;
            }
        }

        if ($input->getOption('fix') === true) {
            $found = $this->fix($found, $sqruff, $projectDir, $output);
        }

        $violations = $sqruff->lint($this->sqls($found));
        $count = 0;
        $parseErrors = false;
        foreach ($found as $path => $nowdocs) {
            foreach ($nowdocs as $nowdoc) {
                foreach (array_shift($violations) ?? [] as $violation) {
                    $output->writeln($this->describe($format, $path, $nowdoc, $violation), OutputInterface::OUTPUT_RAW);
                    $count++;
                    $parseErrors = $parseErrors || $violation->isParseError();
                }
            }
        }

        $output->writeln(sprintf('%d SQL nowdocs checked in %d files: %d findings.', count($this->sqls($found)), count($found), $count));
        if ($count === 0) {
            return Command::SUCCESS;
        }
        $output->writeln('Run with --fix to apply what sqruff can fix.');
        if ($parseErrors) {
            $output->writeln('For SQL that sqruff cannot parse, fix the SQL, or give the nowdoc another label such as MYSQL if it is valid MySQL that sqruff does not support.');
        }
        return Command::FAILURE;
    }

    /**
     * @param array<string, list<SqlNowdoc>> $found
     * @return array<string, list<SqlNowdoc>> the nowdocs as they read after the fix
     */
    private function fix(array $found, Sqruff $sqruff, string $projectDir, OutputInterface $output): array
    {
        $fixed = $sqruff->fix($this->sqls($found));
        foreach ($found as $path => $nowdocs) {
            $sqls = array_splice($fixed, 0, count($nowdocs));
            $before = array_map(static fn(SqlNowdoc $nowdoc): string => $nowdoc->sql, $nowdocs);
            if ($sqls === $before) {
                continue;
            }
            $absolute = Path::join($projectDir, $path);
            $source = $this->rewriter->rewrite($this->filesystem->readFile($absolute), $nowdocs, $sqls);
            $this->filesystem->dumpFile($absolute, $source);
            $found[$path] = $this->finder->find($source);
            $output->writeln('Formatted the SQL nowdocs in ' . $path, OutputInterface::VERBOSITY_VERBOSE);
        }
        return $found;
    }

    /**
     * @param array<string, list<SqlNowdoc>> $found
     * @return list<string>
     */
    private function sqls(array $found): array
    {
        return array_map(static fn(SqlNowdoc $nowdoc): string => $nowdoc->sql, array_merge(...array_values($found)));
    }

    private function describe(string $format, string $path, SqlNowdoc $nowdoc, Violation $violation): string
    {
        $line = $nowdoc->firstLine + $violation->line - 1;
        $column = strlen($nowdoc->indentation) + $violation->column;
        $rule = $violation->code ?? 'parse';
        $message = $violation->isParseError() ? 'sqruff cannot parse this SQL: ' . $violation->message : $violation->message;
        if ($format === 'github') {
            return sprintf(
                '::error file=%s,line=%d,col=%d,title=%s::%s',
                self::escapeProperty($path),
                $line,
                $column,
                self::escapeProperty('sqruff ' . $rule),
                self::escapeData($message),
            );
        }
        return sprintf('%s:%d:%d: error - %s [%s]', $path, $line, $column, $message, $rule);
    }

    /**
     * Encode the message of a workflow command, as the Actions toolkit does.
     */
    private static function escapeData(string $value): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $value);
    }

    /**
     * Encode a property of a workflow command, where `:` and `,` are separators.
     */
    private static function escapeProperty(string $value): string
    {
        return str_replace([':', ','], ['%3A', '%2C'], self::escapeData($value));
    }

    /**
     * @return list<string> paths relative to the project root
     */
    private function selectPaths(InputInterface $input, GitFileLister $git, string $projectDir): array
    {
        $arguments = $input->getArgument('paths');
        $explicit = is_array($arguments) ? array_values(array_filter($arguments, is_string(...))) : [];
        $all = $input->getOption('all') === true;
        $since = $input->getOption('changed-since');
        $hasSince = is_string($since) && $since !== '';
        Assert::count(
            array_filter([$explicit !== [], $all, $hasSince]),
            1,
            'Give exactly one of: file paths, --all, or --changed-since.',
        );
        if ($all) {
            return $git->tracked();
        }
        if ($hasSince) {
            return $git->changedSince($since);
        }
        return array_map(
            static fn(string $path): string => Path::isAbsolute($path) ? Path::makeRelative($path, $projectDir) : Path::canonicalize($path),
            $explicit,
        );
    }

    private function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);
        Assert::stringNotEmpty($value, '--' . $name . ' needs a value.');
        return $value;
    }
}
