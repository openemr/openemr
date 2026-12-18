<?php

/**
 * Wires EHI import into OpenEMR: adds the import console commands to bin/console.
 * Import lives in the EHI exporter module but leaves the export code untouched;
 * the module's openemr.bootstrap.php starts this beside the exporter's Bootstrap.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import;

use OpenEMR\Events\Command\CommandRunnerFilterEvent;
use OpenEMR\Modules\EhiExporter\Import\Command\DisableImportCommand;
use OpenEMR\Modules\EhiExporter\Import\Command\EnableImportCommand;
use OpenEMR\Modules\EhiExporter\Import\Command\ImportCommand;
use OpenEMR\Modules\EhiExporter\Import\Command\RollbackCommand;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class ImportBootstrap
{
    public function __construct(private EventDispatcherInterface $eventDispatcher)
    {
    }

    public function subscribeToEvents(): void
    {
        $this->eventDispatcher->addListener(CommandRunnerFilterEvent::EVENT_NAME, $this->addCommands(...));
    }

    public function addCommands(CommandRunnerFilterEvent $event): void
    {
        $event->setCommand(ImportCommand::class, new ImportCommand());
        $event->setCommand(RollbackCommand::class, new RollbackCommand());
        $event->setCommand(EnableImportCommand::class, new EnableImportCommand());
        $event->setCommand(DisableImportCommand::class, new DisableImportCommand());
    }
}
