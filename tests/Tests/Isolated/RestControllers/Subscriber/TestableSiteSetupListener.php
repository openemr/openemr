<?php

/**
 * Test subclass that stubs out environment-dependent methods so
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
 * Test subclass that stubs out environment-dependent methods so
 * onKernelRequest can run without globals.php, real sessions, or OAuth keys.
 */
class TestableSiteSetupListener extends SiteSetupListener
{
    /** @var array<string, mixed> Track which protected methods were called and with what args */
    public array $calls = [];

    protected function setupApiSession(
        HttpRestRequest $request,
        string $webroot,
        string $siteId,
        bool $isOauth2Request
    ): void {
        $this->calls['setupApiSession'] = [
            'siteId' => $siteId,
            'isOauth2Request' => $isOauth2Request,
        ];
    }

    protected function loadApplicationGlobals(RequestEvent $event, bool $ignoreAuth): mixed
    {
        $this->calls['loadApplicationGlobals'] = ['ignoreAuth' => $ignoreAuth];
        return null;
    }

    protected function setupCoreSessionBridge(HttpRestRequest $request, string $webroot): void
    {
        $this->calls['setupCoreSessionBridge'] = true;
    }

    protected function setupOAuthKeys(mixed $globalsBag, HttpRestRequest $request): void
    {
        $this->calls['setupOAuthKeys'] = true;
        $request->setApiBaseFullUrl('https://localhost/apis');
    }
}
