<?php

/**
 * openemr/interface/modules/zend_modules/public/index.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jacob T.Paul <jacob@zhservices.com>
 * @author    Shalini Balakrishnan <shalini@zhservices.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2013 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * This makes our life easier when dealing with paths. Everything is relative
 * to the application root now.
 */

use Laminas\View\Model\ViewModel;
use Laminas\View\Renderer\RendererInterface;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Core\ModulesApplication;
use OpenEMR\Core\OEEnvBag;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Core\Routing\ZendModuleApplication;
use OpenEMR\Core\Routing\ZendModuleConfigLoader;
use OpenEMR\Core\Routing\ZendModuleContainerFactory;
use OpenEMR\Core\Routing\ZendModuleRouteLoader;
use Psr\Container\ContainerExceptionInterface;

require_once(__DIR__ . "/../../../globals.php");
require_once(__DIR__ . "/../../../../library/options.inc.php");

chdir(dirname(__DIR__));

// Run the application! ModulesApplication is created in globals.php and stashed
// in the globals bag, which is untyped, so narrow it here.
$modulesApplication = OEGlobalsBag::getInstance()->get('modules_application');
if (!$modulesApplication instanceof ModulesApplication) {
    die("global modules_application is not defined.  Cannot run zend module request");
}

// Strangler seam (PHP 8.5 migration off laminas-mvc): when the feature flag is
// on and the request is on the seam's canary allowlist, serve it through the new
// Symfony-routing + OEHttpKernel runtime instead of the legacy Laminas runtime.
// Default is off; even when on, only proven canary routes divert — every other
// route falls through to the legacy runtime, because the resolver shim does not
// yet set up the Laminas MVC controller context that most controllers need.
// See ZendModuleApplication::CANARY_PATHS.
//
// The seam is experimental and opt-in, so any failure during its setup or
// dispatch is treated as non-fatal: log it and fall through to the legacy
// runtime rather than aborting the request. handle() builds the full Response
// before sending, so a throw cannot leave a partially-sent response behind.
if (OEEnvBag::getInstance()->getBoolean('OPENEMR__ZEND_SYMFONY_SEAM')) {
    // Rendering still borrows the legacy ViewRenderer until the seam has its
    // own PhpRenderer. Fetch it only when a seam result renders, so requests
    // the seam does not serve never build it.
    $legacyServices = $modulesApplication->getServiceManager();
    $renderView = static function (ViewModel $model) use ($legacyServices): string {
        $viewRenderer = $legacyServices->get('ViewRenderer');
        if (!$viewRenderer instanceof RendererInterface) {
            throw new \RuntimeException('Module ServiceManager did not provide a Laminas ViewRenderer');
        }

        return $viewRenderer->render($model);
    };
    try {
        $seam = new ZendModuleApplication(
            $modulesApplication->getApplicationConfig(),
            new ZendModuleConfigLoader(),
            new ZendModuleContainerFactory(),
            $renderView,
            OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher(),
            new ZendModuleRouteLoader(__DIR__ . '/..'),
        );

        $request = CurrentRequest::get();
        if ($seam->matches($request->getPathInfo())) {
            $seam->handle($request)->send();
            return;
        }
    } catch (\RuntimeException | ContainerExceptionInterface $seamException) {
        // Recoverable seam failures fall back to the legacy runtime. The seam's
        // own guards plus the Symfony routing / HttpKernel exceptions all extend
        // \RuntimeException. ServiceManager errors, such as a missing service,
        // implement ContainerExceptionInterface but are not all runtime
        // exceptions. \Error and \ErrorException are intentionally NOT
        // caught — those are programmer bugs that should propagate to the global
        // handler, not be masked by a fallback.
        ServiceContainer::getLogger()->error(
            'zend_modules Symfony seam failed; falling back to legacy runtime',
            ['exception' => $seamException],
        );
    }
}

// $time_start = microtime(true);
// run the request lifecycle.  The application has already inited in the globals.php
$modulesApplication->run();
// $time_end = microtime(true);
// echo "App runtime: " . ($time_end - $time_start) . "<br />";
