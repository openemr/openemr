<?php

/**
 * Sends a telemetry event for each REST API request when it terminates.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\RestControllers\Subscriber;

use OpenEMR\Core\OEHttpKernel;
use OpenEMR\Telemetry\TelemetryService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class TelemetryListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE => 'onRequestTerminated',
        ];
    }

    public function onRequestTerminated(TerminateEvent $event)
    {
        $request = $event->getRequest();
        try {
            $session = $request->getSession();
            $userRole = $request->attributes->get('userRole', 'UNKNOWN');
            (new TelemetryService())->trackApiRequestEvent([
                'eventType' => 'API',
                'eventLabel' => strtoupper((string) $session->get('api', 'UNKNOWN')),
                'eventUrl' => $request->getMethod() . ' ' . $request->getPathInfo(),
                'eventTarget' => $userRole,
            ]);
        } catch (\Throwable $e) {
            $kernel = $event->getKernel();
            if ($kernel instanceof OEHttpKernel) {
                $logger = $kernel->getSystemLogger();
                $logger->error("TelemetryListener telemetry error", ['exception' => $e]);
            } else {
                error_log("TelemetryListener telemetry error: " . $e->getMessage());
            }
        }
    }
}
