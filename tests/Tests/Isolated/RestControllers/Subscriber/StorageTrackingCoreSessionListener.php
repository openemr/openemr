<?php

/**
 * Variant that runs the real setupCoreSessionBridge() so we can verify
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
 * Variant that runs the real setupCoreSessionBridge() so we can verify
 * it correctly registers the storage in SessionWrapperFactory.
 * Other environment-dependent methods remain stubbed.
 */
class StorageTrackingCoreSessionListener extends SiteSetupListener
{
    protected function loadApplicationGlobals(RequestEvent $event, bool $ignoreAuth): mixed
    {
        return null;
    }

    protected function setupOAuthKeys(mixed $globalsBag, HttpRestRequest $request): void
    {
        $request->setApiBaseFullUrl('https://localhost/apis');
    }
}
