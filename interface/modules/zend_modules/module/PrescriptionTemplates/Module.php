<?php

/**
 * Prescription templates module configuration
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Amiel Elboim <amielel@matrix.co.il>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (C) 2018 Amiel Elboim <amielel@matrix.co.il>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace PrescriptionTemplates;

use Laminas\ModuleManager\ModuleManager;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;

/**
 * The default module configurator
 *
 * @author suleymanmelikoglu
 */
class Module
{
    /**
     * the implementation of the autoloader provider,
     * returns an array for the AutoloaderFactory
     */
    public function getAutoloaderConfig(): array
    {
        return [
            \Laminas\Loader\ClassMapAutoloader::class => [
                __DIR__ . '/autoload_classmap.php',
            ],
            \Laminas\Loader\StandardAutoloader::class => [
                'namespaces' => [
                    __NAMESPACE__ => __DIR__ . '/src/' . __NAMESPACE__,

                ],
            ],
        ];
    }

    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

    /**
     * load global variables foe every controllers
     * @param ModuleManager $manager
     */
    public function init(ModuleManager $manager)
    {
        $events = $manager->getEventManager();
        $sharedEvents = $events->getSharedManager();

        $sharedEvents->attach(__NAMESPACE__, 'dispatch', function ($e): void {
            // The same permission the prescription list that links here takes. It is checked for
            // the whole module because the template action names are configurable.
            if (!AclMain::aclCheckCore('patients', 'rx')) {
                AccessDeniedHelper::deny('Prescription templates module: patients/rx');
            }
            $controller = $e->getTarget();
            //$controller->layout()->setVariable('status', null);
            $controller->layout('PrescriptionTemplate/layout/layout');
        }, 100);
    }
}
