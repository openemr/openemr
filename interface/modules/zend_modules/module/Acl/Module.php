<?php

/**
 * interface/modules/zend_modules/module/Acl/Module.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jacob T.Paul <jacob@zhservices.com>
 * @author    Basil PT <basil@zhservices.com>
 * @copyright Copyright (c) 2013 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Acl;

use Acl\Model\AclTable;
use Laminas\ModuleManager\ModuleManager;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;

class Module
{
    public function getAutoloaderConfig(): array
    {
        // TODO: verify that we need this namespace autoloader... it should be on by default...
        return [
            \Laminas\Loader\StandardAutoloader::class => [
                'namespaces' => [
                    __NAMESPACE__ => __DIR__ . '/src/' . __NAMESPACE__,
                ],
            ],
        ];
    }

    public function getServiceConfig(): array
    {
        return [
            'factories' => [
                AclTable::class => fn($sm): AclTable => new AclTable(),
            ],
        ];
    }

    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

    public function init(ModuleManager $moduleManager)
    {
        $sharedEvents = $moduleManager->getEventManager()->getSharedManager();
        $sharedEvents->attach(__NAMESPACE__, 'dispatch', function ($e): void {
            // The module ACL editor is opened from the module manager, so every action takes the
            // permission the module manager takes.
            if (!AclMain::aclCheckCore('admin', 'manage_modules')) {
                AccessDeniedHelper::deny('Acl module: admin/manage_modules');
            }
            $controller = $e->getTarget();
            $controller->layout('acl/layout/layout');
            $route = $controller->getEvent()->getRouteMatch();
            $controller->getEvent()->getViewModel()->setVariables([
                'current_controller' => $route->getParam('controller'),
                'current_action' => $route->getParam('action'),
            ]);
        }, 100);
    }
}
