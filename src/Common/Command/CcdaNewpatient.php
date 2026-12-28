<?php

/**
 * CcdaNewpatient class.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2022 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Command;

use Carecoordination\Model\CarecoordinationTable;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class CcdaNewpatient extends Command
{
    protected function configure(): void
    {
        $this
            ->setName('openemr:ccda-newpatient')
            ->setDescription('Import new patient from audit table id and ccda document id')
            ->addUsage('--site=default --am_id=5 --document_id=7')
            ->setDefinition(
                new InputDefinition([
                    new InputOption('am_id', null, InputOption::VALUE_REQUIRED, 'The master audit table id of patient that will be imported as a new patient'),
                    new InputOption('document_id', null, InputOption::VALUE_REQUIRED, 'The ccda document id that was imported into the audit table'),
                    new InputOption('debug', null, InputOption::VALUE_NONE, 'Turns on debug mode.'),
                    new InputOption('site', null, InputOption::VALUE_REQUIRED, 'Name of site', 'default'),
                    new InputOption('auth_name', null, InputOption::VALUE_REQUIRED, 'Auth from session', ''),
                ])
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (empty($input->getOption('document_id'))) {
            $output->writeln('document_id parameter is missing (required), so exiting');
            return 2;
        }
        if (empty($input->getOption('am_id'))) {
            $output->writeln('am_id parameter is missing (required), so exiting');
            return 2;
        }
        if (empty($input->getOption('auth_name'))) {
            $output->writeln('auth_name parameter is missing (required), so exiting');
            return 2;
        }

        SessionUtil::setSession('authUser', $input->getOption('auth_name'));

        $symfonyStyler = new SymfonyStyle($input, $output);
        $careCoordinationTable = OEGlobalsBag::getInstance()->get('modules_application')->getServiceManager()->build(CarecoordinationTable::class);
        if ($careCoordinationTable instanceof CarecoordinationTable) {
            if ($input->getOption('debug') !== false) {
                $careCoordinationTable->setCommandLineStyler($symfonyStyler);
                $careCoordinationTable->getImportService()->setCommandLineStyler($symfonyStyler);
            }
            if (!$careCoordinationTable->insert_patient($input->getOption('am_id'), $input->getOption('document_id'))) {
                $output->writeln('No patient was created: the document already belongs to a patient');
                return Command::FAILURE;
            }
        }
        return 0;
    }
}
