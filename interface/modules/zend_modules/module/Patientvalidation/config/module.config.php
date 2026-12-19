<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Dror Golan <drorgo@matrix.co.il>
 * @copyright Copyright (c) 2016 matrix israel
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Patientvalidation;

use Interop\Container\ContainerInterface;
use Laminas\Router\Http\Segment;
use Patientvalidation\Controller\PatientvalidationController;
use Patientvalidation\Model\PatientDataTable;

return [

    /* declare all controllers */
    'controllers' => [
        'factories' => [
            PatientvalidationController::class =>  fn(ContainerInterface $container, $requestedName): PatientvalidationController => new PatientvalidationController($container->get(PatientDataTable::class))
        ],
    ],

    /**
     * routing configuration.
     * for more option and details - http://zf2.readthedocs.io/en/latest/in-depth-guide/understanding-routing.html?highlight=routing
     */
    'router' => [
        'routes' => [
            'patientvalidation' => [
                'type'    => Segment::class,
                'options' => [
                    'route'    => '/patientvalidation[/:action][/:id]',
                    'constraints' => [
                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                        'id'     => '[0-9]+',
                    ],
                    'defaults' => [
                        'controller' => PatientvalidationController::class,
                        'action'     => 'index',
                    ],
                ],
            ],
        ],
    ],


    'view_manager' => [
        'template_path_stack' => [
            'patientvalidation' => __DIR__ . '/../view',
        ],
    ],

    'service_manager' => [
        'factories' => [
            PatientDataTable::class => fn (ContainerInterface $container, $requestedName): PatientDataTable => new PatientDataTable(),
        ],
    ]
];
