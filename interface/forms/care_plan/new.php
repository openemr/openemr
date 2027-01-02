<?php

/**
 * Care plan form new.php - thin entry point delegating to CarePlanController.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jacob T Paul <jacob@zhservices.com>
 * @author    Vinish K <vinish@zhservices.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2015 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @copyright Copyright (c) 2017-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2018-2025 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2025 Open Plan IT Ltd. <support@openplanit.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Twig\TwigContainer;
use OpenEMR\Controllers\Interface\Forms\CarePlan\CarePlanController;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Forms\CarePlanFormService;
use OpenEMR\Services\FormService;

$globalsBag = OEGlobalsBag::getInstance();
$srcdir = $globalsBag->getSrcDir();

require_once("$srcdir/options.inc.php");

EncounterFormAccess::requireViewAccess(CurrentRequest::get()->query, 'id', 'care_plan');

$formService = new FormService();
// resolves to openemr/interface/ so that templates are found in /forms/care_plan/templates
$twigContainer = new TwigContainer(__DIR__ . '/../../', $globalsBag->getKernel());

$controller = new CarePlanController(
    new CarePlanFormService($formService),
    $formService,
    $twigContainer->getTwig(),
    SessionWrapperFactory::getInstance()->getActiveSession(),
    ServiceContainer::getLogger(),
    $globalsBag->getString('rootdir'),
    $globalsBag->getWebRoot(),
    $globalsBag->getString('v_js_includes'),
);

$controller->newAction(CurrentRequest::get())->send();
