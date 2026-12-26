<?php

/**
 * @package   OpenEMR
 * @author    Amiel Elboim <amielel@matrix.co.il>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2018 Amiel Elboim <amielel@matrix.co.il>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace PrescriptionTemplates;

use Interop\Container\ContainerInterface;
use Laminas\Router\Http\Segment;
use PrescriptionTemplates\Controller\HtmlTemplatesController;
use PrescriptionTemplates\Controller\PdfTemplatesController;

return [

    'controllers' => [
        'factories' => [
            HtmlTemplatesController::class => fn(ContainerInterface $container, $requestedName): \PrescriptionTemplates\Controller\HtmlTemplatesController => new HtmlTemplatesController(),
            PdfTemplatesController::class => fn(ContainerInterface $container, $requestedName): \PrescriptionTemplates\Controller\PdfTemplatesController => new PdfTemplatesController($container)
        ]
    ],
    'router' => [
        'routes' => [
            'p_html_template' => [
                'type'    => Segment::class,
                'options' => [
                    'route'    => '/prescription-html-template[/:action][/:method]',
                    'constraints' => [
                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                        'method'     => '[a-zA-Z][a-zA-Z0-9_-]*',
                    ],
                    'defaults' => [
                        'controller' => HtmlTemplatesController::class,
                        'action'     => 'default'
                    ],
                ],
            ],
            'p_pdf_template' => [

                'type'    => Segment::class,
                'options' => [
                    'route'    => '/prescription-pdf-template[/:action][/:method]',
                    'constraints' => [
                        'action' => '[a-zA-Z][a-zA-Z0-9_-]*',
                        'method'     => '[a-zA-Z][a-zA-Z0-9_-]*',
                    ],
                    'defaults' => [
                        'controller' => PdfTemplatesController::class,
                        'action'     => 'default'
                    ],
                ],
            ],
        ],
    ],
    'view_manager' => [
        'template_path_stack' => [
            'PrescriptionTemplate' => __DIR__ . '/../view',
        ],
        'template_map' => [
            'PrescriptionTemplate/layout/layout' => __DIR__ . '/../view/layout/layout.phtml',
        ]

    ],
];
