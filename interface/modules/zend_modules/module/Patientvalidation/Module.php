<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Dror Golan <drorgo@matrix.co.il>
 * @copyright Copyright (c) 2016 matrix israel
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Patientvalidation;

use Laminas\ModuleManager\ModuleManager;
use OpenEMR\Common\Session\SessionWrapperFactory;

class Module
{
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
     *
     * @param ModuleManager $manager
     */
    public function init(ModuleManager $manager)
    {
        $events = $manager->getEventManager();
        $sharedEvents = $events->getSharedManager();

        $sharedEvents->attach(__NAMESPACE__, 'dispatch', function ($e): void {
            $controller = $e->getTarget();
            //$controller->layout()->setVariable('status', null);
            $controller->layout('layout/layout.phtml');

            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            //global variable of language direction
            $controller->layout()->setVariable('language_direction', $session->get('language_direction'));
            $controller->layout()->setVariable('status', null);
            //variable that get object with all js variables from php
        }, 100);
    }
}
