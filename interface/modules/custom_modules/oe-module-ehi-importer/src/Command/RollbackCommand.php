<?php

/**
 * bin/console ehi-importer:rollback: deletes the records a batch created.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiImporter\Command;

use OpenEMR\Modules\EhiImporter\Batch\DatabaseBatchStore;
use OpenEMR\Modules\EhiImporter\Batch\DatabaseTransaction;
use OpenEMR\Modules\EhiImporter\Import\ImportException;
use OpenEMR\Modules\EhiImporter\Import\ImportRunner;
use OpenEMR\Modules\EhiImporter\Importer\Importers;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class RollbackCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->setName('ehi-importer:rollback')
            ->setDescription('Undo an import batch')
            ->setHelp(
                "Deletes the records the batch created, in reverse order, in one transaction. Records the batch only\n"
                . "linked to are left alone. Refuses if anything still refers to a created record."
            )
            ->addArgument('batch', InputArgument::REQUIRED, 'Batch id printed by ehi-importer:import')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'OpenEMR administrator running the rollback');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $batch = $input->getArgument('batch');
        if (!is_string($batch) || preg_match('/^[1-9]\d*$/', $batch) !== 1) {
            $io->error('The batch id must be a positive whole number');
            return Command::INVALID;
        }
        $user = $input->getOption('user');

        try {
            (new AdminUsers())->idOf(is_string($user) ? $user : '');
            $runner = new ImportRunner(new DatabaseBatchStore(), new DatabaseTransaction(), Importers::all());
            $deleted = $runner->rollback((int) $batch);
        } catch (ImportException $e) {
            // our own messages, written for the user
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $io->success('Batch ' . $batch . ' rolled back: ' . $deleted . ' records deleted.');
        return Command::SUCCESS;
    }
}
