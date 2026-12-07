<?php

/**
 * bin/console ehi:import-disable: turns EHI import off before its end date.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Command;

use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class DisableImportCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->setName('ehi:import-disable')
            ->setDescription('Turn EHI import off')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'OpenEMR administrator turning import off');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user = $input->getOption('user');
        $username = is_string($user) ? $user : '';
        try {
            (new AdminUsers())->idOf($username);
        } catch (ImportException $e) {
            // our own messages, written for the user
            $io->error($e->getMessage());
            return Command::FAILURE;
        }
        $io->success(ImportServices::importSwitch()->disable($username) ? 'EHI import is turned off.' : 'EHI import was already off.');
        return Command::SUCCESS;
    }
}
