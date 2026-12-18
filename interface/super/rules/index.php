<?php

/**
 * Clinical decision rules administration: routes each request to its rules
 * controller and sends the response.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Aron Racho <aron@mi-squred.com>
 * @author    Jerry Padgett
 * @copyright Copyright (C) 2010-2011 Aron Racho <aron@mi-squred.com>
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\ClinicalDecisionRules\Interface\ControllerRouter;
use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Csrf\CsrfInvalidException;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\Configuration\ConfigurationChangeNotifier;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

try {
    $request = CurrentRequest::get();
    $controllerRouter = new ControllerRouter(
        ConfigurationChangeNotifier::forLegacyRequest(SessionWrapperFactory::getInstance()->getActiveSession())
    );
    $response = $controllerRouter->route($request);
} catch (AccessDeniedException | CsrfInvalidException $e) {
    $response = AccessDeniedHelper::createDeniedResponse(
        "ACL check failed for admin/super: Rules - " . $e->getMessage(),
        xl("Rules")
    );
} catch (NotFoundHttpException $e) {
    // Log the exception
    ServiceContainer::getLogger()->error($e->getMessage(), ['exception' => $e]);
    $contents = ServiceContainer::getTwig()->render('error/404.html.twig');
    // Send the error response
    $response = new Response($contents, 404);
} catch (\Throwable $e) {
    // Log the exception
    ServiceContainer::getLogger()->error($e->getMessage(), ['exception' => $e]);
    $contents =  ServiceContainer::getTwig()->render('error/general_http_error.html.twig');
    // Send the error response
    $response = new Response($contents, 500);
}

// Send the normal response
$response->send();
