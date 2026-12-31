<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Query parameter "v" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/language/csv/validate_csv.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "redirect" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-comlink-telehealth/public/index-portal.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "site" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-comlink-telehealth/public/index-portal.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "aggregators" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/PaymentProcessing/Sphere/SpherePayment.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "trxcustid" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/PaymentProcessing/Sphere/SpherePayment.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "trxcustid_licensekey" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/PaymentProcessing/Sphere/SpherePayment.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "trxcustomfield\\[1\\]" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/PaymentProcessing/Sphere/SpherePayment.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "trxcustomfield\\[2\\]" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/PaymentProcessing/Sphere/SpherePayment.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "trxcustomfield\\[3\\]" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/PaymentProcessing/Sphere/SpherePayment.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "trxoperator" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/PaymentProcessing/Sphere/SpherePayment.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "category" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/RestControllers/SMART/ScopeConsentResolver.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "identifier" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/Import/FhirBundleImporter.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "code" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Questionnaire/Observation/ObservationExtractionWriter.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "action" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/Api/AddressBookClientAdminTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "address_book_uuid" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Api/AddressBookClientAdminTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "csrf_token" is concatenated by hand\\.$#',
    'count' => 4,
    'path' => __DIR__ . '/../../tests/Tests/Api/AddressBookClientAdminTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "patient" is concatenated by hand\\.$#',
    'count' => 6,
    'path' => __DIR__ . '/../../tests/Tests/Api/SmartV2ConstraintScopeApiTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "console" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/E2e/BbCreateStaffTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "sSearch" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/E2e/PatientFinderTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "uuid" is concatenated by hand\\.$#',
    'count' => 10,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Controllers/Interface/Task/TaskListControllerTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "category" is concatenated by hand\\.$#',
    'count' => 14,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/RestControllers/SMART/ScopeConsentResolverIsolatedTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "category\\[\\]" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/RestControllers/SMART/ScopeConsentResolverIsolatedTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "status" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/library/fixtures/helpful-die.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "csrf_token_form" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Forms/LbfCreateAndEditTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "formname" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Forms/LbfCreateAndEditTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "id" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Forms/LbfCreateAndEditTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "layout_id" is concatenated by hand\\.$#',
    'count' => 6,
    'path' => __DIR__ . '/../../tests/Tests/Services/Forms/LbfCreateAndEditTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "set_encounter" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Forms/LbfCreateAndEditTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "set_pid" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Forms/LbfCreateAndEditTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "csrf_token_form" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Forms/LbfSavePathTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "formname" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Forms/LbfSavePathTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "id" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Forms/LbfSavePathTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "set_encounter" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Forms/LbfSavePathTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "set_pid" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Services/Forms/LbfSavePathTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "iss" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/SmartLaunch/SmartLaunchQuestionnaireTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "module_id" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/AclAdministrationPermissionTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "eid" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/AppointmentDialogTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "action" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/ControllerAccessTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "controller" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/ControllerAccessTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "sub_action" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/ControllerAccessTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "csrf_token_form" is concatenated by hand\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/DashboardFragmentPermissionTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "p" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/DashboardFragmentPermissionTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "pid" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/DashboardFragmentPermissionTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "set_pid" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/DashboardFragmentPermissionTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "action" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/DocumentAccessTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "doc_id" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/DocumentAccessTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "document_id" is concatenated by hand\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/DocumentAccessTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "patient_id" is concatenated by hand\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/DocumentAccessTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "csrf_token_form" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/FieldValueEscapingTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "formname" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/FieldValueEscapingTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "id" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/FieldValueEscapingTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "recid" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/PortalPatientApiContractTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "csrf_token_form" is concatenated by hand\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/ReferralResendEndpointTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "set_pid" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/ReferralResendEndpointTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "transid" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/ReferralResendEndpointTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Query parameter "patient_id" is concatenated by hand\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/WebUi/RequisitionPageAccessTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
