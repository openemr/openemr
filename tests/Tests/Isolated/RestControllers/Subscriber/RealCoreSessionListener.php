<?php

/**
 * Variant that runs the real setupCoreSessionBridge so its body
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\RestControllers\Subscriber;

use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\RestControllers\Subscriber\SiteSetupListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Variant that runs the real setupCoreSessionBridge so its body
 * gets coverage. Other environment-dependent methods remain stubbed.
 * Extends SiteSetupListener directly so the real method runs.
 */
class RealCoreSessionListener extends SiteSetupListener
{
    protected function loadApplicationGlobals(RequestEvent $event, bool $ignoreAuth): mixed
    {
        return null;
    }

    protected function setupOAuthKeys(mixed $globalsBag, HttpRestRequest $request): void
    {
        $request->setApiBaseFullUrl('https://localhost/apis');
    }

    protected function setupCoreSessionBridge(HttpRestRequest $request, string $webroot): void
    {
        $session = new \Symfony\Component\HttpFoundation\Session\Session(
            new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage()
        );
        $session->start();
        $request->setSession($session);
    }
}
