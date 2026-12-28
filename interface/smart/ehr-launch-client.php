<?php

/**
 * ehr-launch-client.php  Main entry point for the OpenEMR OAUTH2 / SMART client in ehr launch
 * Allows a smart app to launch into the OpenEMR EHR in a seamless interaction
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2023 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Csrf\CsrfInvalidException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\FHIR\SMART\SmartLaunchController;
use OpenEMR\Services\Questionnaire\QuestionnaireAvailabilityService;

$controller = new SmartLaunchController(new QuestionnaireAvailabilityService(SessionWrapperFactory::getInstance(), EventAuditLogger::getInstance(), ServiceContainer::getLogger()));

$intentData = [];
try {
    $intentData['appointment_id'] = $_REQUEST['appointment_id'] ?? null;
    $intentData['questionnaire_id'] = InputString::of(CurrentRequest::get()->query, 'questionnaire_id');
    $intentData['questionnaire_response_id'] = InputString::of(CurrentRequest::get()->query, 'questionnaire_response_id');
    $controller->redirectAndLaunchSmartApp(
        $_REQUEST['intent'] ?? null,
        $_REQUEST['client_id'] ?? null,
        $_REQUEST['csrf_token'] ?? null,
        $intentData
    );
} catch (CsrfInvalidException) {
    CsrfUtils::csrfNotVerified();
} catch (AccessDeniedException $exception) {
    ServiceContainer::getLogger()->critical($exception->getMessage(), ["trace" => $exception->getTraceAsString()]);
    die();
} catch (\Throwable $exception) {
    ServiceContainer::getLogger()->error($exception->getMessage(), ["trace" => $exception->getTraceAsString()]);
    die("Unknown system error occurred");
}
