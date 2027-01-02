<?php

/**
 * Logs exceptions that laminas-mvc catches. It renders its own error page for
 * them, so they never reach ErrorHandler, which logs every other uncaught
 * exception.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Core;

use Laminas\EventManager\EventManagerInterface;
use Laminas\Mvc\MvcEvent;
use Psr\Log\LoggerInterface;

final readonly class ModuleErrorLogger
{
    // Run before the default priority of 1, where a listener could stop the event.
    private const PRIORITY = 1000;

    public function __construct(private LoggerInterface $logger)
    {
    }

    public function attach(EventManagerInterface $events): void
    {
        $events->attach(MvcEvent::EVENT_DISPATCH_ERROR, $this->logException(...), self::PRIORITY);
        $events->attach(MvcEvent::EVENT_RENDER_ERROR, $this->logException(...), self::PRIORITY);
    }

    /** Logs nothing for an error without an exception, such as an unknown URL. */
    private function logException(MvcEvent $event): void
    {
        $exception = $event->getParam('exception');
        if ($exception instanceof \Throwable) {
            $this->logger->critical('Uncaught exception in a Laminas module', ['exception' => $exception]);
        }
    }
}
