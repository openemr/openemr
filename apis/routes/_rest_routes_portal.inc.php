<?php

/**
 * Portal API Routes
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Matthew Vita <matthewvita48@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Yash Raj Bothra <yashrajbothra786@gmail.com>
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018 Matthew Vita <matthewvita48@gmail.com>
 * @copyright Copyright (c) 2018-2020 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2019-2021 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2020 Yash Raj Bothra <yashrajbothra786@gmail.com>
 * @copyright Copyright (c) 2024 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\RestControllers\AppointmentRestController;
use OpenEMR\RestControllers\EncounterRestController;
use OpenEMR\RestControllers\PatientRestController;
use Psr\Http\Message\ResponseInterface;

// Note that the portal (api) route is only for patient role
//  (there is a mechanism in place to ensure only patient role can access the portal (api) route)
return [
    "GET /portal/patient" => function (HttpRestRequest $request) {
        return (new PatientRestController())->getOne($request->getPatientUUIDString(), $request);
    },
    "GET /portal/patient/encounter" => function (HttpRestRequest $request): ResponseInterface {
        return (new EncounterRestController())->getAll($request->getPatientUUIDString(), $request);
    },
    "GET /portal/patient/encounter/:euuid" => function (string $euuid, HttpRestRequest $request): ResponseInterface {
        return (new EncounterRestController())->getOne($request->getPatientUUIDString(), $euuid, $request);
    },
    "GET /portal/patient/appointment" => function (HttpRestRequest $request) {
        return (new AppointmentRestController())->getAllForPatientByUuid($request->getPatientUUIDString());
    },
    "GET /portal/patient/appointment/:auuid" => function ($auuid, HttpRestRequest $request) {
        return (new AppointmentRestController())->getOneForPatient($auuid, $request->getPatientUUIDString());
    }
];
