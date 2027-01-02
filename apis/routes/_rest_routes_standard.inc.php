<?php

/**
 * Standard API Routes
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
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\RestControllers\AllergyIntoleranceRestController;
use OpenEMR\RestControllers\AppointmentRestController;
use OpenEMR\RestControllers\Authorization\RestApiAclPermissionChecker;
use OpenEMR\RestControllers\BackgroundServiceRestController;
use OpenEMR\RestControllers\ConditionRestController;
use OpenEMR\RestControllers\DocumentRestController;
use OpenEMR\RestControllers\DrugRestController;
use OpenEMR\RestControllers\EmployerRestController;
use OpenEMR\RestControllers\EncounterRestController;
use OpenEMR\RestControllers\FacilityRestController;
use OpenEMR\RestControllers\ImmunizationRestController;
use OpenEMR\RestControllers\InsuranceCompanyRestController;
use OpenEMR\RestControllers\InsuranceReopenChargesRestController;
use OpenEMR\RestControllers\InsuranceRestController;
use OpenEMR\RestControllers\ListRestController;
use OpenEMR\RestControllers\MessageRestController;
use OpenEMR\RestControllers\PatientRestController;
use OpenEMR\RestControllers\PractitionerRestController;
use OpenEMR\RestControllers\PrescriptionRestController;
use OpenEMR\RestControllers\ProcedureRestController;
use OpenEMR\RestControllers\ProductRegistrationRestController;
use OpenEMR\RestControllers\RestControllerHelper;
use OpenEMR\RestControllers\TransactionRestController;
use OpenEMR\RestControllers\UserRestController;
use OpenEMR\RestControllers\VersionRestController;
use OpenEMR\Services\Search\SearchQueryConfig;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return [
    "GET /api/facility" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "users");
        return (new FacilityRestController())->getAll($request, $request->query->all());
    },
    "GET /api/facility/:fuuid" => function ($fuuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "users");

        return (new FacilityRestController())->getOne($fuuid, $request);
    },
    "POST /api/facility" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "super");
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new FacilityRestController())->post($data, $request);
    },
    "PUT /api/facility/:fuuid" => function ($fuuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "super");
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new FacilityRestController())->patch($fuuid, $data, $request);
    },
    "GET /api/patient" => function (HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "demo");
        try {
            $config = SearchQueryConfig::createConfigFromQueryParams($request->query->all());
        } catch (\InvalidArgumentException) {
            $errorReturn = [
                'validationErrors' => ['search' => ['invalid or unsupported search parameter']]
            ];
            return RestControllerHelper::responseHandler($errorReturn, null, 400);
        }

        return (new PatientRestController())->getAll($request, $request->query->all(), $config);
    },

    "POST /api/patient" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "demo", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new PatientRestController())->post($data, $request);
    },

    "PUT /api/patient/:puuid" => function (string $puuid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "demo", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new PatientRestController())->put($puuid, $data, $request);
    },
    "GET /api/patient/:puuid" => function ($puuid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "demo");

        return (new PatientRestController())->getOne($puuid, $request);
    },
    "GET /api/patient/:puuid/encounter" => function (string $puuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "auth_a");

        return (new EncounterRestController())->getAll($puuid, $request);
    },

    "POST /api/patient/:puuid/encounter" => function (string $puuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "auth_a", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new EncounterRestController())->post($puuid, $data, $request);
    },

    "PUT /api/patient/:puuid/encounter/:euuid" => function (string $puuid, string $euuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "auth_a", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new EncounterRestController())->put($puuid, $euuid, $data, $request);
    },
    "GET /api/patient/:puuid/encounter/:euuid" => function (string $puuid, string $euuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "auth_a");

        return (new EncounterRestController())->getOne($puuid, $euuid, $request);
    },
    "GET /api/patient/:pid/encounter/:eid/soap_note" => function ($pid, $eid, HttpRestRequest $request): Response {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "notes");

        return (new EncounterRestController())->getSoapNotes($pid, $eid);
    },

    "POST /api/patient/:pid/encounter/:eid/vital" => function ($pid, $eid, HttpRestRequest $request): Response|array {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "notes", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new EncounterRestController())->postVital($pid, $eid, $data);
    },
    "PUT /api/patient/:pid/encounter/:eid/vital/:vid" => function ($pid, $eid, $vid, HttpRestRequest $request): Response|array {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "notes", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new EncounterRestController())->putVital($pid, $eid, $vid, $data);
    },
    "GET /api/patient/:pid/encounter/:eid/vital" => function ($pid, $eid, HttpRestRequest $request): Response {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "notes");

        return (new EncounterRestController())->getVitals($pid, $eid);
    },
    "GET /api/patient/:pid/encounter/:eid/vital/:vid" => function ($pid, $eid, $vid, HttpRestRequest $request): Response {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "notes");

        return (new EncounterRestController())->getVital($pid, $eid, $vid);
    },
    "GET /api/patient/:pid/encounter/:eid/soap_note/:sid" => function ($pid, $eid, $sid, HttpRestRequest $request): Response {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "notes");

        return (new EncounterRestController())->getSoapNote($pid, $eid, $sid);
    },

    "POST /api/patient/:pid/encounter/:eid/soap_note" => function ($pid, $eid, HttpRestRequest $request): Response|array {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "notes", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new EncounterRestController())->postSoapNote($pid, $eid, $data);
    },
    "PUT /api/patient/:pid/encounter/:eid/soap_note/:sid" => function ($pid, $eid, $sid, HttpRestRequest $request): Response|array {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "notes", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new EncounterRestController())->putSoapNote($pid, $eid, $sid, $data);
    },
    "GET /api/practitioner" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "users");
        return (new PractitionerRestController())->getAll($request, $request->query->all());
    },
    "GET /api/practitioner/:pruuid" => function ($pruuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "users");
        return (new PractitionerRestController())->getOne($pruuid, $request);
    },
    "POST /api/practitioner" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "users", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));
        return (new PractitionerRestController())->post($data, $request);
    },
    "PUT /api/practitioner/:pruuid" => function ($pruuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "users", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));
        return (new PractitionerRestController())->patch($pruuid, $data, $request);
    },
    "GET /api/medical_problem" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "notes");

        return (new ConditionRestController())->getAll($request);
    },
    "GET /api/medical_problem/:muuid" => function (string $muuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "notes");

        return (new ConditionRestController())->getOne($muuid, $request);
    },
    "GET /api/patient/:puuid/medical_problem" => function (string $puuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "encounters", "notes");
        return (new ConditionRestController())->getAll($request, ['puuid' => $puuid]);
    },
    "GET /api/patient/:puuid/medical_problem/:muuid" => function (string $puuid, string $muuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new ConditionRestController())->getAll($request, ['puuid' => $puuid, 'condition_uuid' => $muuid]);
    },

    "POST /api/patient/:puuid/medical_problem" => function (string $puuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new ConditionRestController())->post($puuid, $data, $request);
    },
    "PUT /api/patient/:puuid/medical_problem/:muuid" => function (string $puuid, string $muuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new ConditionRestController())->put($puuid, $muuid, $data, $request);
    },
    "DELETE /api/patient/:puuid/medical_problem/:muuid" => function (string $puuid, string $muuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", 'write');

        return (new ConditionRestController())->delete($puuid, $muuid, $request);
    },
    "GET /api/allergy" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new AllergyIntoleranceRestController())->getAll($request);
    },
    "GET /api/allergy/:auuid" => function (string $auuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new AllergyIntoleranceRestController())->getOne($auuid, $request);
    },
    "GET /api/patient/:puuid/allergy" => function (string $puuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new AllergyIntoleranceRestController())->getAll($request, ['puuid' => $puuid]);
    },
    "GET /api/patient/:puuid/allergy/:auuid" => function (string $puuid, string $auuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new AllergyIntoleranceRestController())->getAll($request, ['puuid' => $puuid, 'allergy_uuid' => $auuid]);
    },

    "POST /api/patient/:puuid/allergy" => function (string $puuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new AllergyIntoleranceRestController())->post($puuid, $data, $request);
    },
    "PUT /api/patient/:puuid/allergy/:auuid" => function (string $puuid, string $auuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new AllergyIntoleranceRestController())->put($puuid, $auuid, $data, $request);
    },
    "DELETE /api/patient/:puuid/allergy/:auuid" => function (string $puuid, string $auuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", 'write');

        return (new AllergyIntoleranceRestController())->delete($puuid, $auuid, $request);
    },
    "GET /api/patient/:pid/medication" => function ($pid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new ListRestController())->getAll($pid, "medication");
    },

    "POST /api/patient/:pid/medication" => function ($pid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new ListRestController())->post($pid, "medication", $data);
    },
    "PUT /api/patient/:pid/medication/:mid" => function (string $pid, string $mid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new ListRestController())->put($pid, $mid, "medication", $data);
    },
    "GET /api/patient/:pid/medication/:mid" => function ($pid, $mid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new ListRestController())->getOne($pid, "medication", $mid);
    },
    "DELETE /api/patient/:pid/medication/:mid" => function ($pid, $mid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", 'write');

        return (new ListRestController())->delete($pid, $mid, "medication");
    },
    "GET /api/patient/:pid/surgery" => function ($pid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new ListRestController())->getAll($pid, "surgery");
    },
    "GET /api/patient/:pid/surgery/:sid" => function ($pid, $sid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new ListRestController())->getOne($pid, "surgery", $sid);
    },
    "DELETE /api/patient/:pid/surgery/:sid" => function ($pid, $sid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", 'write');

        return (new ListRestController())->delete($pid, $sid, "surgery");
    },

    "POST /api/patient/:pid/surgery" => function ($pid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new ListRestController())->post($pid, "surgery", $data);
    },
    "PUT /api/patient/:pid/surgery/:sid" => function (string $pid, string $sid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new ListRestController())->put($pid, $sid, "surgery", $data);
    },
    "GET /api/patient/:pid/dental_issue" => function ($pid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new ListRestController())->getAll($pid, "dental");
    },
    "GET /api/patient/:pid/dental_issue/:did" => function ($pid, $did, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new ListRestController())->getOne($pid, "dental", $did);
    },
    "DELETE /api/patient/:pid/dental_issue/:did" => function ($pid, $did, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", 'write');

        return (new ListRestController())->delete($pid, $did, "dental");
    },

    "POST /api/patient/:pid/dental_issue" => function ($pid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new ListRestController())->post($pid, "dental", $data);
    },
    "PUT /api/patient/:pid/dental_issue/:did" => function (string $pid, string $did, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new ListRestController())->put($pid, $did, "dental", $data);
    },
    "GET /api/patient/:pid/appointment" => function ($pid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "appt");

        return (new AppointmentRestController())->getAllForPatient($pid);
    },
    "POST /api/patient/:pid/appointment" => function ($pid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "appt", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new AppointmentRestController())->post($pid, $data);
    },
    "GET /api/appointment" => function (HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "appt");

        return (new AppointmentRestController())->getAll();
    },
    "GET /api/appointment/:eid" => function ($eid, HttpRestRequest $request): Response {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "appt");

        return (new AppointmentRestController())->getOne($eid);
    },
    "DELETE /api/patient/:pid/appointment/:eid" => function (string $pid, string $eid, HttpRestRequest $request): Response {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "appt", 'write');

        return (new AppointmentRestController())->delete($pid, $eid);
    },
    "GET /api/patient/:pid/appointment/:eid" => function (string $pid, string $eid, HttpRestRequest $request): Response {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "appt");
        return (new AppointmentRestController())->getOneScopedByPatient($pid, $eid);
    },

    "GET /api/list/:list_name" => function ($list_name, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "lists", "default");

        return (new ListRestController())->getOptions($list_name);
    },
    "GET /api/user" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "users");

        return (new UserRestController())->getAll($request, $request->query->all());
    },
    "GET /api/user/:uuid" => function (string $uuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "users");

        return (new UserRestController())->getOne($uuid, $request);
    },
    "GET /api/version" => function (HttpRestRequest $request) {
        return (new VersionRestController())->getOne();
    },
    "GET /api/product" => function (HttpRestRequest $request) {
        return (new ProductRegistrationRestController())->getOne();
    },
    "GET /api/insurance_company" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "acct", "bill");

        return (new InsuranceCompanyRestController())->getAll($request);
    },
    "GET /api/insurance_company/:iid" => function ($iid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "acct", "bill");

        return (new InsuranceCompanyRestController())->getOne($iid);
    },
    "GET /api/insurance_type" => function (HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "acct", "bill");

        return (new InsuranceCompanyRestController())->getInsuranceTypes();
    },

    "POST /api/insurance_company" => function (HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "acct", "bill", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new InsuranceCompanyRestController())->post($request, $data);
    },
    "PUT /api/insurance_company/:iid" => function ($iid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "acct", "bill", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new InsuranceCompanyRestController())->put($request, $iid, $data);
    },
    "POST /api/patient/:pid/document" => function ($pid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "docs", ['write','addonly']);
        $controller = new DocumentRestController();
        $controller->setSession($request->getSession());

        return $controller->postWithPath($pid, $request->query->get('path'), $_FILES['document'], $request->query->get('eid'));
    },
    "GET /api/patient/:pid/document" => function ($pid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "docs");

        return (new DocumentRestController())->getAllAtPath($pid, $request->query->get('path'));
    },
    "GET /api/patient/:pid/document/:did" => function ($pid, $did, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "docs");

        return (new DocumentRestController())->downloadFile($pid, $did);
    },
    "GET /api/patient/:puuid/employer" => function ($puuid, HttpRestRequest $request) {
        if (!UuidRegistry::isValidStringUUID($puuid)) {
            $errorReturn = [
                'validationErrors' => [ 'uuid' => ['Invalid UUID format']]
            ];
            return RestControllerHelper::responseHandler($errorReturn, null, 400);
        }

        $searchParams = $request->getQueryParams();
        if ($request->isPatientRequest()) {
            // For patient portal users, force the UUID to match the authenticated patient.
            $searchParams['puuid'] = $request->getPatientUUIDString();
        } else {
            // For staff users, verify they have permission to view demographic data.
            RestApiAclPermissionChecker::getInstance()->check($request, "patients", "demo");
            $searchParams['puuid'] = $puuid;
        }

        // Try to get the data. The service layer will handle non-existent UUIDs.
        $return = (new EmployerRestController())->getAll($request, $searchParams);

        return $return;
    },
    "GET /api/patient/:puuid/insurance" => function ($puuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "demo");
        $searchParams = $request->getQueryParams();
        $searchParams['puuid'] = $puuid;
        if ($request->isPatientRequest()) {
            $searchParams['puuid'] = $request->getPatientUUIDString();
        }

        return (new InsuranceRestController())->getAll($request, $searchParams);
    },
    'GET /api/patient/:puuid/insurance/$swap-insurance' => function (string $puuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "demo", 'write');
        if ($request->isPatientRequest()) {
            $puuid = $request->getPatientUUIDString() ?? throw new AccessDeniedHttpException('Patient request has no bound patient');
        }
        $type = $request->getQueryParam('type');
        $insuranceUuid = $request->getQueryParam('uuid');

        return (new InsuranceRestController())->operationSwapInsurance($puuid, $type, $insuranceUuid, $request);
    },
    "GET /api/patient/:puuid/insurance/:uuid" => function (string $puuid, string $uuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "demo");
        if ($request->isPatientRequest()) {
            $puuid = $request->getPatientUUIDString() ?? throw new AccessDeniedHttpException('Patient request has no bound patient');
        }

        return (new InsuranceRestController())->getOne($uuid, $puuid, $request);
    },

    // Reopening charges is a billing action, so both methods need acct/bill/write
    // on top of the demographics ACL the other insurance routes check.
    'GET /api/patient/:puuid/insurance/:insuranceUuid/$reopen-charges' => function (string $puuid, string $insuranceUuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "demo");
        RestApiAclPermissionChecker::getInstance()->check($request, "acct", "bill", 'write');

        return (new InsuranceReopenChargesRestController())->getCandidates($request, $puuid, $insuranceUuid);
    },
    'POST /api/patient/:puuid/insurance/:insuranceUuid/$reopen-charges' => function (string $puuid, string $insuranceUuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "demo");
        RestApiAclPermissionChecker::getInstance()->check($request, "acct", "bill", 'write');

        return (new InsuranceReopenChargesRestController())->reopen($request, $puuid, $insuranceUuid);
    },
    "PUT /api/patient/:puuid/insurance/:insuranceUuid" => function (string $puuid, string $insuranceUuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "demo", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new InsuranceRestController())->put($puuid, $insuranceUuid, $data, $request);
    },
    "POST /api/patient/:puuid/insurance" => function (string $puuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "demo", ['write','addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new InsuranceRestController())->post($puuid, $data, $request);
    },
    "POST /api/patient/:pid/message" => function ($pid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "notes", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new MessageRestController())->post($pid, $data);
    },
    "GET /api/patient/:pid/transaction" => function (string $pid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "trans");

        return (new TransactionRestController())->GetPatientTransactions($pid, $request);
    },

    "POST /api/patient/:pid/transaction" => function (string $pid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "trans", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new TransactionRestController())->CreateTransaction($pid, $data, $request);
    },
    "PUT /api/transaction/:tid" => function (string $tid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "trans", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new TransactionRestController())->UpdateTransaction($tid, $data, $request);
    },
    "PUT /api/patient/:pid/message/:mid" => function ($pid, $mid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "notes", 'write');
        $data = (array) (json_decode(file_get_contents("php://input")));

        return (new MessageRestController())->put($pid, $mid, $data);
    },
    "DELETE /api/patient/:pid/message/:mid" => function ($pid, $mid, HttpRestRequest $request) {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "notes", 'write');

        return (new MessageRestController())->delete($pid, $mid);
    },
    "GET /api/immunization" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new ImmunizationRestController())->getAll($request, $request->query->all());
    },
    "GET /api/immunization/:uuid" => function (string $uuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new ImmunizationRestController())->getOne($uuid, $request);
    },
    "GET /api/procedure" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new ProcedureRestController())->getAll($request);
    },
    "GET /api/procedure/:uuid" => function (string $uuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new ProcedureRestController())->getOne($uuid, $request);
    },
    "GET /api/drug" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new DrugRestController())->getAll($request);
    },
    "GET /api/drug/:uuid" => function (string $uuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "med");

        return (new DrugRestController())->getOne($uuid, $request);
    },
    // Prescription routes are gated on `patients/rx` (not `patients/med`) so a
    // caller with only Medical Records / History read scope cannot reach these
    // endpoints. Write operations (POST, DELETE) additionally require the
    // `write` (or `addonly` on POST) permission bit, so a caller with only
    // `patients/rx` view access cannot create or deactivate prescriptions.
    "GET /api/prescription" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "rx");
        return (new PrescriptionRestController())->getAll($request);
    },
    "GET /api/prescription/:uuid" => function ($uuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "rx");
        return (new PrescriptionRestController())->getOne($uuid, $request);
    },
    "POST /api/prescription" => function (HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "rx", ['write', 'addonly']);
        $data = (array) (json_decode(file_get_contents("php://input")));
        return (new PrescriptionRestController())->post($data, $request);
    },
    "DELETE /api/prescription/:uuid" => function ($uuid, HttpRestRequest $request): ResponseInterface {
        RestApiAclPermissionChecker::getInstance()->check($request, "patients", "rx", ['write']);
        return (new PrescriptionRestController())->delete($uuid, $request);
    },
    "GET /api/background_service" => function (HttpRestRequest $request): Response {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "super");
        return (new BackgroundServiceRestController())->listAll();
    },
    "GET /api/background_service/:name" => function (string $name, HttpRestRequest $request): Response {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "super");
        return (new BackgroundServiceRestController())->getOne($name);
    },
    // Named via the `$run` operation suffix (rather than a plain `/run`
    // segment) so HttpRestParsedRoute's resource parsing keeps the resource
    // on `background_service` and surfaces `$run` as the operation. That
    // makes OAuth2 scope checks resolve to `<scope>/background_service.$run`
    // rather than `<scope>/run.c`, which would require a resource scope
    // that does not and should not exist. The run-all-due operation below
    // uses the same convention for the same reason.
    'POST /api/background_service/:name/$run' => function (string $name, HttpRestRequest $request): JsonResponse|Response {
        RestApiAclPermissionChecker::getInstance()->check($request, "admin", "super");
        $body = file_get_contents("php://input");
        $data = [];
        if (is_string($body) && $body !== '') {
            $decoded = json_decode($body, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return new \Symfony\Component\HttpFoundation\JsonResponse(
                    ['error' => 'Invalid JSON payload'],
                    \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST,
                );
            }
            $data = is_array($decoded) ? $decoded : [];
        }
        return (new BackgroundServiceRestController())->runService($name, $data);
    },
    // No request_authorization_check on "/api/background_service/$run":
    // this endpoint advances only services that are due, cannot force-run,
    // and cannot bypass intervals. Any authenticated user calling it has
    // no more effect than the cron scheduler. ACL-gating it would prevent
    // the main-tab poll from working for non-admin users (see #11664).
    'POST /api/background_service/$run' => function (HttpRestRequest $request): Response {
        $controller = new BackgroundServiceRestController(
            sessionFactory: $request->isLocalApi() ? SessionWrapperFactory::getInstance() : null,
        );
        return $controller->runAllDue($request);
    },
];
