<?php

/**
 * Observation Form Delete action.
 * TODO: would be better to just make all of this a controller action, but in the desire to just quickly finish this
 * , I went this route.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jacob T Paul <jacob@zhservices.com>
 * @author    Vinish K <vinish@zhservices.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2015 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @copyright Copyright (c) 2017-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");
/**
 * @global string $srcdir defined in globals.php
 */
global $srcdir;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Twig\TwigContainer;
use OpenEMR\Controllers\Interface\Forms\Observation\ObservationController;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\FormService;
use OpenEMR\Services\ObservationService;

$formId = EncounterFormAccess::requireSaveAccess(CurrentRequest::get()->query, 'form_id', 'observation');
EncounterFormAccess::requirePositiveFormId($formId, 'observation');

$logger = ServiceContainer::getLogger();

try {
    // Create controller and handle request
    $request = CurrentRequest::get();
    $service = new ObservationService();
    $formService = new FormService();
    // resolves to openemer/interface/  so that templates will be found in /forms/observation/templates
    $twigContainer = new TwigContainer(__DIR__ . '/../../', OEGlobalsBag::getInstance()->getKernel());
    $controller = new ObservationController($service, $formService, $twigContainer->getTwig());
    $response = $controller->deleteAction($request);
    $response->send();
} catch (\Throwable $e) {
    // Handle any exceptions that may occur
    $logger->error("Failed to create new observation form", ['exception' => $e]);
    echo xlt("An error occurred while trying to create a new observation form. Please try again later.");
}
