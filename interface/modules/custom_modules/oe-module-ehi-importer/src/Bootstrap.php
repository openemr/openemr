<?php

/**
 * Wires the importer into OpenEMR: adds its console commands to bin/console.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiImporter;

use OpenEMR\Events\Command\CommandRunnerFilterEvent;
use OpenEMR\Modules\EhiImporter\Command\ImportCommand;
use OpenEMR\Modules\EhiImporter\Command\RollbackCommand;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class Bootstrap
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
    }
}
