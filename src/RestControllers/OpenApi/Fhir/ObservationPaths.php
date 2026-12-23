<?php

/**
 * OpenAPI paths for the FHIR Observation routes
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Yash Bothra <yashrajbothra786@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2020 Yash Bothra <yashrajbothra786@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\RestControllers\OpenApi\Fhir;

use OpenApi\Attributes as OA;

/**
 * FhirGenericRestController serves these routes. This class holds only their
 * OpenAPI documentation.
 */
#[OA\Get(
    path: '/fhir/Observation/{uuid}',
    description: 'Returns a single Observation resource.',
    tags: ['fhir'],
    parameters: [
        new OA\Parameter(
            name: 'uuid',
            in: 'path',
            description: 'The uuid for the Observation resource.',
            required: true,
            schema: new OA\Schema(type: 'string')
        ),
    ],
    responses: [
        new OA\Response(
            response: '200',
            description: 'Standard Response',
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    properties: [
                        new OA\Property(
                            property: 'json object',
                            description: 'FHIR Json object.',
                            type: 'object'
                        ),
                    ],
                    example: [
                        'id' => '946da61e-0597-485e-9dfd-a87205ea56b3',
                        'meta' => [
                            'versionId' => '1',
                            'lastUpdated' => '2021-09-20T04:12:16+00:00',
                        ],
                        'resourceType' => 'Observation',
                        'status' => 'final',
                        'category' => [
                            [
                                'coding' => [
                                    [
                                        'system' => 'http://terminology.hl7.org/CodeSystem/observation-category',
                                        'code' => 'vital-signs',
                                    ],
                                ],
                            ],
                        ],
                        'code' => [
                            'coding' => [
                                [
                                    'system' => 'http://loinc.org',
                                    'code' => '85354-9',
                                    'display' => 'Blood pressure systolic and diastolic',
                                ],
                            ],
                        ],
                        'subject' => [
                            'reference' => 'Patient/946da619-c631-431a-a282-487cd6fb7802',
                            'type' => 'Patient',
                        ],
                        'effectiveDateTime' => '2015-08-31T00:00:00+00:00',
                        'component' => [
                            [
                                'code' => [
                                    'coding' => [
                                        [
                                            'system' => 'http://loinc.org',
                                            'code' => '8480-6',
                                            'display' => 'Systolic blood pressure',
                                        ],
                                    ],
                                ],
                                'valueQuantity' => [
                                    'value' => 122,
                                    'unit' => 'mm[Hg]',
                                    'system' => 'http://unitsofmeasure.org',
                                    'code' => 'mm[Hg]',
                                ],
                            ],
                            [
                                'code' => [
                                    'coding' => [
                                        [
                                            'system' => 'http://loinc.org',
                                            'code' => '8462-4',
                                            'display' => 'Diastolic blood pressure',
                                        ],
                                    ],
                                ],
                                'valueQuantity' => [
                                    'value' => 77,
                                    'unit' => 'mm[Hg]',
                                    'system' => 'http://unitsofmeasure.org',
                                    'code' => 'mm[Hg]',
                                ],
                            ],
                        ],
                    ]
                )
            )
        ),
        new OA\Response(response: '400', ref: '#/components/responses/badrequest'),
        new OA\Response(response: '401', ref: '#/components/responses/unauthorized'),
        new OA\Response(response: '404', ref: '#/components/responses/uuidnotfound'),
    ],
    security: [['openemr_auth' => []]]
)]
#[OA\Get(
    path: '/fhir/Observation',
    summary: 'Returns a list of Observation resources.',
    description: 'Returns a list of Observation resources. Returns the following types of Observation resources, Advance Directives, Care Experience Preferences, Occupation, Social Determinants of Health, Laboratory, Simple Observations, Social History, Questionnaire Responses, Treatment Intervention Preferences, Vital Signs.',
    tags: ['fhir'],
    parameters: [
        new OA\Parameter(
            name: '_id',
            in: 'query',
            description: 'The uuid for the Observation resource.',
            required: false,
            schema: new OA\Schema(type: 'string')
        ),
        new OA\Parameter(
            name: '_lastUpdated',
            in: 'query',
            description: 'Allows filtering resources by the _lastUpdated field. A FHIR Instant value in the format YYYY-MM-DDThh:mm:ss.sss+zz:zz.  See FHIR date/time modifiers for filtering options (ge,gt,le, etc)',
            required: false,
            schema: new OA\Schema(type: 'string')
        ),
        new OA\Parameter(
            name: 'patient',
            in: 'query',
            description: 'The uuid for the patient.',
            required: false,
            schema: new OA\Schema(type: 'string')
        ),
        new OA\Parameter(
            name: 'code',
            in: 'query',
            description: 'The code of the Observation resource.',
            required: false,
            schema: new OA\Schema(type: 'string')
        ),
        new OA\Parameter(
            name: 'category',
            in: 'query',
            description: 'The category of the Observation resource. Taken from one of these valid category codes http://terminology.hl7.org/CodeSystem/observation-category',
            required: false,
            schema: new OA\Schema(type: 'string')
        ),
        new OA\Parameter(
            name: 'date',
            in: 'query',
            description: 'The datetime of the Observation resource.',
            required: false,
            schema: new OA\Schema(type: 'string')
        ),
    ],
    responses: [
        new OA\Response(
            response: '200',
            description: 'Standard Response',
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    properties: [
                        new OA\Property(
                            property: 'json object',
                            description: 'FHIR Json object.',
                            type: 'object'
                        ),
                    ],
                    example: [
                        'meta' => [
                            'lastUpdated' => '2021-09-14T09:13:51',
                        ],
                        'resourceType' => 'Bundle',
                        'type' => 'collection',
                        'total' => 0,
                        'link' => [
                            [
                                'relation' => 'self',
                                'url' => 'https://localhost:9300/apis/default/fhir/Observation',
                            ],
                        ],
                    ]
                )
            )
        ),
        new OA\Response(response: '400', ref: '#/components/responses/badrequest'),
        new OA\Response(response: '401', ref: '#/components/responses/unauthorized'),
    ],
    security: [['openemr_auth' => []]]
)]
#[OA\Post(
    path: '/fhir/Observation',
    description: 'Creates a new Observation resource. Only vital sign Observations are writable; '
        . 'Observations whose code belongs to a category OpenEMR derives from other records '
        . '(social history, SDOH, patient and employer demographics) are rejected rather than dropped.',
    tags: ['fhir'],
    requestBody: new OA\RequestBody(
        required: true,
        content: new OA\MediaType(
            mediaType: 'application/json',
            schema: new OA\Schema(type: 'object')
        )
    ),
    responses: [
        new OA\Response(response: '201', description: 'Observation resource created'),
        new OA\Response(response: '400', ref: '#/components/responses/badrequest'),
        new OA\Response(response: '401', ref: '#/components/responses/unauthorized'),
        new OA\Response(response: '403', ref: '#/components/responses/forbidden'),
    ],
    security: [['openemr_auth' => []]]
)]
#[OA\Put(
    path: '/fhir/Observation/{uuid}',
    description: 'Modifies an Observation resource. The uuid identifies one vital sign on one '
        . 'vitals record, so Observation.code must match the code that uuid was issued for.',
    tags: ['fhir'],
    parameters: [
        new OA\Parameter(
            name: 'uuid',
            in: 'path',
            description: 'The uuid for the Observation resource.',
            required: true,
            schema: new OA\Schema(type: 'string')
        ),
    ],
    requestBody: new OA\RequestBody(
        required: true,
        content: new OA\MediaType(
            mediaType: 'application/json',
            schema: new OA\Schema(type: 'object')
        )
    ),
    responses: [
        new OA\Response(response: '200', description: 'Observation resource updated'),
        new OA\Response(response: '400', ref: '#/components/responses/badrequest'),
        new OA\Response(response: '401', ref: '#/components/responses/unauthorized'),
        new OA\Response(response: '403', ref: '#/components/responses/forbidden'),
    ],
    security: [['openemr_auth' => []]]
)]
final class ObservationPaths
{
}
