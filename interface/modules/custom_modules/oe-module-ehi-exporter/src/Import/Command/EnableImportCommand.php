<?php

/**
 * bin/console ehi:import-enable: turns EHI import on for a limited number of days.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Command;

use OpenEMR\Modules\EhiExporter\Import\Access\ImportSwitch;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\ImportException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class EnableImportCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->setName('ehi:import-enable')
            ->setDescription('Turn EHI import on for a limited number of days')
            ->setHelp(
                "EHI import is off by default. This turns it on until the given number of days has passed, after which\n"
                . "it turns itself off. Running it again replaces the end date. Every change goes to the audit log."
            )
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'OpenEMR administrator turning import on')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Days to keep import on, 1 to ' . ImportSwitch::MAX_DAYS, (string) ImportSwitch::DEFAULT_DAYS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user = $input->getOption('user');
        $username = is_string($user) ? $user : '';
        $days = $input->getOption('days');
        if (!is_string($days) || preg_match('/^\d{1,3}$/', $days) !== 1) {
            $io->error('Give --days as a whole number from 1 to ' . ImportSwitch::MAX_DAYS);
            return Command::INVALID;
        }
        try {
            $userId = (new AdminUsers())->idOf($username);
            $window = ImportServices::importSwitch()->enable($username, $userId, (int) $days);
        } catch (ImportException $e) {
            // our own messages, written for the user
            $io->error($e->getMessage());
            return Command::FAILURE;
        }
        $io->success('EHI import is on until ' . ImportSwitch::shown($window->enabledUntil) . '.');
        $io->writeln('To turn it off sooner: bin/console ehi:import-disable --user=<admin>');
        return Command::SUCCESS;
    }
}
