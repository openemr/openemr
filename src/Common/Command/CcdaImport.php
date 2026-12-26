<?php

/**
 * CcdaImport class.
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

class CcdaImport extends Command
{
    protected function configure(): void
    {
        $this
            ->setName('openemr:ccda-import')
            ->setDescription('Import ccda into ccda table from a document id')
            ->addUsage('--site=default --document_id=5')
            ->setDefinition(
                new InputDefinition([
                    new InputOption('document_id', null, InputOption::VALUE_REQUIRED, 'Document id that will be imported into the ccda table'),
                    new InputOption('debug', null, InputOption::VALUE_NONE, 'Turns on debug mode.'),
                    new InputOption('site', null, InputOption::VALUE_REQUIRED, 'Name of site', 'default'),
                    new InputOption('auth_name', null, InputOption::VALUE_REQUIRED, 'Auth from session', ''),
                ])
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $documentId = $input->getOption('document_id');
        if (!is_string($documentId) || !ctype_digit($documentId) || (int) $documentId === 0) {
            $output->writeln('document_id parameter is missing or is not a document id (required), so exiting');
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
            if (!$careCoordinationTable->import((int) $documentId)) {
                // A failure, so a script doesn't go on to use the audit record of some other document.
                $output->writeln('The document was not imported: it has a patient, was deleted or was imported already');
                return Command::FAILURE;
            }
        }
        return 0;
    }
}
