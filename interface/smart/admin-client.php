<?php

/**
 * admin-client.php  Main entry point for the OpenEMR OAUTH2 / SMART client registration management page
 * Provides functionality to see the list of registered client's and the ability to enable / disable
 * client registrations.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2020 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// need to make sure our autoloader is present.
/**
 * @var \OpenEMR\Core\OEGlobalsBag $oeGlobals
 */
$oeGlobals = require_once("../globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Csrf\CsrfInvalidException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\HttpSessionFactory;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\FHIR\SMART\ClientAdminController;

try {
    // TODO: @adunsulag at some point we'd like to have a CoreApplication like the ApiApplication that will dispatch controllers, refactor this once we have that
    $request = CurrentRequest::get();
    $sessionFactory = new HttpSessionFactory($request, $oeGlobals->getString('web_root'), HttpSessionFactory::SESSION_TYPE_CORE);
    $session = $sessionFactory->createSession();
    $router = new ClientAdminController(
        $oeGlobals,
        $session,
        new ClientRepository(),
        'admin-client.php',
        ServiceContainer::getClock(),
        EventAuditLogger::getInstance(),
    );
    $response = $router->dispatch($request);
    $response->send();
} catch (CsrfInvalidException) {
    CsrfUtils::csrfNotVerified();
} catch (AccessDeniedException $exception) {
    ServiceContainer::getLogger()->critical($exception->getMessage(), ["trace" => $exception->getTraceAsString()]);
    die();
} catch (\Throwable $exception) {
    ServiceContainer::getLogger()->error($exception->getMessage(), ["trace" => $exception->getTraceAsString()]);
    die("Unknown system error occurred");
}
