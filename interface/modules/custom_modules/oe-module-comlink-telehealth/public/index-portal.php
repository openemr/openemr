<?php

/**
 * Handles API requests for patient portal.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2022 Comlink Inc <https://comlinkinc.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// landing page definition -- where to go if something goes wrong
// this should trim the following path /interface/modules/custom_modules/oe-module-comlink-telehealth/public/
// this should get us to the main openemr directory and include the webroot path if we have it
// we have to do this as we don't have access to the globals.php file yet.
$originalPath = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$basePath = dirname($originalPath, 6);
$query = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_QUERY);
$redirect = $originalPath . "?";
if (!empty($query)) {
    $redirect .= $query;
}
// need to retain the webroot if we have one
$landingpage = $basePath . "portal/index.php?site=" . urlencode($_GET['site_id'] ?? '') . "&redirect=" . urlencode($redirect);
$skipLandingPageError = true;

// since we are working inside the portal we have to use the portal session verification logic here...
require_once "../../../../../portal/verify_session.php";

use Comlink\OpenEMR\Modules\TeleHealthModule\Bootstrap;
use Comlink\OpenEMR\Modules\TeleHealthModule\Controller\TeleconferenceRoomController;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$kernel = OEGlobalsBag::getInstance()->getKernel();
$bootstrap = new Bootstrap($kernel->getEventDispatcher(), $kernel);
$roomController = $bootstrap->getTeleconferenceRoomController(true);
$request = CurrentRequest::get();
$sessionPid = $session->get('pid');
$queryVars = TeleconferenceRoomController::portalQueryVars(
    $request->query->all(),
    is_int($sessionPid) || is_string($sessionPid) ? $sessionPid : null,
    $request->headers->get('apicsrftoken')
);
$action = $queryVars['action'] ?? '';
$roomController->dispatch($action, $queryVars);
exit;
