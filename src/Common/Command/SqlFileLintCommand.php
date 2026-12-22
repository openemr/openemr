<?php

/**
 * Lints .sql files, such as those under sql/ and the form and module SQL, with sqruff, failing only on changed lines
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Command;

use OpenEMR\Common\SqlLint\ChangedLines;
use OpenEMR\Common\SqlLint\ReportFormat;
use OpenEMR\Common\SqlLint\Severity;
use OpenEMR\Common\SqlLint\Sqruff;
use OpenEMR\Common\System\EnvironmentVariable;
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
    name: 'openemr:sql-file-lint',
    description: 'Lint .sql files with sqruff, failing only on the lines a change touches'
)]
final class SqlFileLintCommand extends Command
{
    public function __construct(
        private readonly Filesystem $filesystem = new Filesystem(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('paths', InputArgument::IS_ARRAY | InputArgument::REQUIRED, '.sql files to check, relative to the project root')
            ->addOption('changed-since', null, InputOption::VALUE_REQUIRED, 'Report the lines changed since the merge base of this ref and HEAD; defaults to $PRE_COMMIT_FROM_REF, or HEAD')
            ->addOption('all-lines', null, InputOption::VALUE_NONE, 'Report every line, changed or not')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'Report as text, or as github workflow annotations', ReportFormat::Text->value)
            ->addOption('sqruff', null, InputOption::VALUE_REQUIRED, 'The sqruff executable: a name to look up on PATH, or a path relative to the project root', 'sqruff')
            ->addOption('config', null, InputOption::VALUE_REQUIRED, 'sqruff configuration file, relative to the project root', 'sql/.sqruff')
            ->addOption('project-dir', null, InputOption::VALUE_REQUIRED, 'Project root', dirname(__DIR__, 3))
            ->setHelp(<<<'HELP'
                Checks whole .sql files against the sqruff configuration, but reports only
                the findings on lines changed since a base commit, so lines written before
                the check existed do not fail it. A file that is new since the base counts
                as changed throughout.

                SQL that sqruff cannot parse is a warning, wherever it is, and never fails
                the check: the upgrade tests decide what MySQL accepts, and sqruff's noqa
                comments cannot silence a parse error.

                Run with --skip-globals; the command needs no database.

                Examples:
                  <info>php bin/console --skip-globals %command.name% sql/8_5_0-to-8_6_0_upgrade.sql</info>
                  <info>php bin/console --skip-globals %command.name% --changed-since=upstream/master sql/database.sql</info>
                  <info>php bin/console --skip-globals %command.name% --all-lines sql/database.sql</info>
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $projectDir = $this->stringOption($input, 'project-dir');
        $formatName = $this->stringOption($input, 'format');
        Assert::oneOf($formatName, ReportFormat::values(), '--format must be one of: %2$s.');
        $format = ReportFormat::from($formatName);
        $binary = $this->stringOption($input, 'sqruff');
        $sqruff = new Sqruff(
            str_contains($binary, '/') ? Path::makeAbsolute($binary, $projectDir) : $binary,
            Path::makeAbsolute($this->stringOption($input, 'config'), $projectDir),
        );

        $sources = [];
        foreach ($this->paths($input, $projectDir) as $path) {
            $absolute = Path::join($projectDir, $path);
            if (Path::getExtension($path, true) !== 'sql' || !is_file($absolute)) {
                continue;
            }
            // Sqruff ends each SQL string with a newline of its own.
            $source = $this->filesystem->readFile($absolute);
            $sources[$path] = str_ends_with($source, "\n") ? substr($source, 0, -1) : $source;
        }

        $allLines = $input->getOption('all-lines') === true;
        $changed = $allLines ? [] : $this->changedLines($input, $projectDir, array_keys($sources));
        $violations = $sqruff->lint(array_values($sources));
        $errors = 0;
        $warnings = 0;
        foreach (array_keys($sources) as $path) {
            $lines = $changed[$path] ?? null;
            foreach (array_shift($violations) ?? [] as $violation) {
                if ($violation->isParseError()) {
                    $output->writeln($format->describe($path, $violation->line, $violation->column, $violation, Severity::Warning), OutputInterface::OUTPUT_RAW);
                    $warnings++;
                    continue;
                }
                if ($lines !== null && !isset($lines[$violation->line])) {
                    continue;
                }
                $output->writeln($format->describe($path, $violation->line, $violation->column, $violation), OutputInterface::OUTPUT_RAW);
                $errors++;
            }
        }

        $scope = $allLines ? 'in all lines' : 'on changed lines';
        $output->writeln(sprintf('%d SQL files checked: %d findings %s, %d warnings.', count($sources), $errors, $scope, $warnings));
        if ($errors === 0) {
            return Command::SUCCESS;
        }
        $output->writeln('Fix these lines by hand: sqruff fix would rewrite every line of the file. See sql/.sqruff for the style.');
        return Command::FAILURE;
    }

    /**
     * @return list<string> paths relative to the project root
     */
    private function paths(InputInterface $input, string $projectDir): array
    {
        $arguments = $input->getArgument('paths');
        $paths = is_array($arguments) ? array_values(array_filter($arguments, is_string(...))) : [];
        return array_map(
            static fn(string $path): string => Path::isAbsolute($path) ? Path::makeRelative($path, $projectDir) : Path::canonicalize($path),
            $paths,
        );
    }

    /**
     * @param list<string> $paths
     * @return array<string, ?array<int, true>> each file's changed lines, or null for a file that is new since the base
     */
    private function changedLines(InputInterface $input, string $projectDir, array $paths): array
    {
        $git = new ChangedLines($projectDir);
        $base = $git->base($this->changedSince($input));
        $changed = [];
        foreach ($paths as $path) {
            $changed[$path] = $git->since($base, $path);
        }
        return $changed;
    }

    private function changedSince(InputInterface $input): string
    {
        $ref = $input->getOption('changed-since');
        if (is_string($ref) && $ref !== '') {
            return $ref;
        }
        $fromRef = EnvironmentVariable::get('PRE_COMMIT_FROM_REF');
        return $fromRef === null || $fromRef === '' ? 'HEAD' : $fromRef;
    }

    private function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);
        if (!is_string($value) || $value === '') {
            throw new \InvalidArgumentException(sprintf('--%s needs a value.', $name));
        }
        return $value;
    }
}
