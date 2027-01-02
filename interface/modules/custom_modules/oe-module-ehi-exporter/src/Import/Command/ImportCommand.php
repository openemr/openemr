<?php

/**
 * bin/console ehi:import: previews, dry-runs or runs an import.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Command;

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use OpenEMR\Modules\EhiExporter\Import\Batch\BatchCounts;
use OpenEMR\Modules\EhiExporter\Import\Batch\DatabaseBatchStore;
use OpenEMR\Modules\EhiExporter\Import\Batch\DatabaseTransaction;
use OpenEMR\Modules\EhiExporter\Import\Batch\NewBatch;
use OpenEMR\Modules\EhiExporter\Import\Importer\Importers;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportException;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportPlanner;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportRunner;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\TablePlan;
use OpenEMR\Modules\EhiExporter\Import\Source\CsvOptions;
use OpenEMR\Modules\EhiExporter\Import\Source\EhiCsvReader;
use OpenEMR\Modules\EhiExporter\Import\Source\SimpleTemplateReader;
use OpenEMR\Modules\EhiExporter\Import\Source\SourceFormat;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class ImportCommand extends Command
{
    private const SOURCE_SYSTEM_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    protected function configure(): void
    {
        $this
            ->setName('ehi:import')
            ->setDescription('Import EHI tables or a simple one-row-per-patient CSV template')
            ->setHelp(
                "Reads either a directory of <table>.csv files from the EHI exporter or a single simple patient CSV file.\n"
                . "Always shows the plan first. With --preview it stops there; with --dry-run it writes everything and\n"
                . "rolls it back. Otherwise it imports in one transaction and prints a batch id for ehi:rollback."
            )
            ->addArgument('format', InputArgument::REQUIRED, 'Source format: ' . implode(', ', array_map(static fn(SourceFormat $format): string => $format->value, SourceFormat::cases())))
            ->addArgument('path', InputArgument::REQUIRED, 'EHI export directory for ehi-csv, or a patient CSV file for simple-csv')
            ->addOption('source-system', null, InputOption::VALUE_REQUIRED, 'Name for the system the data came from; re-runs with the same name skip rows already imported')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'OpenEMR administrator to record the import under')
            ->addOption('preview', null, InputOption::VALUE_NONE, 'Show the plan and stop')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Write everything, then roll it back')
            ->addOption('delimiter', null, InputOption::VALUE_REQUIRED, 'Field delimiter; \t for tab', ',')
            ->addOption('enclosure', null, InputOption::VALUE_REQUIRED, 'Field enclosure', '"')
            ->addOption('encoding', null, InputOption::VALUE_REQUIRED, 'Character encoding of the files, e.g. Windows-1252', 'UTF-8');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $format = SourceFormat::tryFrom(self::stringArgument($input, 'format'));
        if ($format === null) {
            $io->error('Unknown source format; use one of: ' . implode(', ', array_map(static fn(SourceFormat $format): string => $format->value, SourceFormat::cases())));
            return Command::INVALID;
        }
        $path = realpath(self::stringArgument($input, 'path'));
        if ($path === false
            || ($format === SourceFormat::EhiCsv && !is_dir($path))
            || ($format === SourceFormat::SimpleCsv && !is_file($path))
        ) {
            $io->error($format === SourceFormat::EhiCsv
                ? 'The path for ehi-csv must be a directory'
                : 'The path for simple-csv must be a CSV file');
            return Command::INVALID;
        }
        $sourceSystem = self::stringOption($input, 'source-system');
        if (preg_match(self::SOURCE_SYSTEM_PATTERN, $sourceSystem) !== 1) {
            $io->error('Give --source-system: 1 to 64 letters, digits, dots, dashes or underscores');
            return Command::INVALID;
        }
        try {
            $options = CsvOptions::fromCommandLine(
                self::stringOption($input, 'delimiter'),
                self::stringOption($input, 'enclosure'),
                self::stringOption($input, 'encoding'),
            );
            $username = self::stringOption($input, 'user');
            $userId = (new AdminUsers())->idOf($username);
        } catch (\InvalidArgumentException | ImportException $e) {
            // our own messages, written for the user
            $io->error($e->getMessage());
            return Command::INVALID;
        }
        try {
            ImportServices::importSwitch()->requireOpen($username);
        } catch (ImportException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $importers = Importers::all();
        if ($format === SourceFormat::SimpleCsv && !isset($importers['patient_data'])) {
            $io->error('The simple patient template produces patient_data rows, but this build does not yet include a patient_data importer.');
            return Command::FAILURE;
        }
        try {
            if ($format === SourceFormat::EhiCsv) {
                $reader = new EhiCsvReader(new Filesystem(new LocalFilesystemAdapter($path)), $options);
            } else {
                $content = file_get_contents($path);
                if ($content === false) {
                    throw new \RuntimeException('Could not read the patient CSV file');
                }
                $reader = new SimpleTemplateReader($content, $options);
            }
        } catch (\Throwable $e) {
            $io->error('Could not read the import source: ' . $e->getMessage());
            return Command::INVALID;
        }
        $batches = new DatabaseBatchStore();
        $planner = new ImportPlanner($batches);

        $plans = [];
        foreach ($importers as $table => $importer) {
            if ($reader->has($table)) {
                $plans[] = $planner->plan($reader, $importer, $sourceSystem);
            }
        }
        $unsupported = array_values(array_diff($reader->tables(), array_keys($importers)));
        if ($plans === []) {
            $io->error('The directory has no file for a table this version imports: ' . implode(', ', array_map(static fn(string $table): string => $table . '.csv', array_keys($importers))));
            return Command::FAILURE;
        }

        (new PlanRenderer($io))->render($plans, $unsupported);
        $blocking = array_sum(array_map(static fn(TablePlan $plan): int => count($plan->blockingRows()), $plans));

        if ((bool) $input->getOption('preview')) {
            return $blocking === 0 ? Command::SUCCESS : Command::FAILURE;
        }

        $runner = new ImportRunner($batches, new DatabaseTransaction(), $importers);
        $tables = array_map(static fn(TablePlan $plan): string => $plan->table(), $plans);
        $batch = new NewBatch($format, $sourceSystem, $path, $reader->hash($tables), $userId);

        if ((bool) $input->getOption('dry-run')) {
            $counts = $runner->dryRun($plans, $batch);
            $io->success('Dry run: ' . self::describe($counts) . '. Nothing was saved.');
            if ($blocking > 0) {
                $io->warning($blocking . ' rows are ambiguous or invalid and were left out; a real run will refuse to start until they are fixed.');
                return Command::FAILURE;
            }
            return Command::SUCCESS;
        }

        if ($blocking > 0) {
            $io->error($blocking . ' rows are ambiguous or invalid; fix them before importing. Nothing was saved.');
            return Command::FAILURE;
        }
        [$batchId, $counts] = $runner->run($plans, $batch);
        ImportServices::auditLog()->record(
            $username,
            'EHI import batch ' . $batchId . ' from ' . $sourceSystem . ': ' . self::describe($counts) . '; files sha256 ' . $batch->sourceHash
        );
        $io->success('Batch ' . $batchId . ': ' . self::describe($counts) . '.');
        $io->writeln('To undo it: bin/console ehi:rollback ' . $batchId . ' --user=<admin>');
        return Command::SUCCESS;
    }

    private static function describe(BatchCounts $counts): string
    {
        return sprintf(
            '%d rows read, %d inserted, %d linked to existing records, %d already imported',
            $counts->read,
            $counts->inserted,
            $counts->linked,
            $counts->skipped,
        );
    }

    private static function stringArgument(InputInterface $input, string $name): string
    {
        $value = $input->getArgument($name);
        return is_string($value) ? $value : '';
    }

    private static function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);
        return is_string($value) ? $value : '';
    }
}
