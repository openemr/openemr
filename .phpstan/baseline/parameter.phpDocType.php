<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$category_id with type mixed is not subtype of native type float\\|int\\|string\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../controllers/C_Document.class.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$key with type string is incompatible with native type bool\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../custom/code_types.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$pid with type mixed is not subtype of native type int\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-prior-authorizations/src/Controller/AuthorizationService.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$data with type Installer\\\\Controller\\\\unknown_type is incompatible with native type array\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Installer/src/Installer/Controller/InstallerController.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$dateArray with type array\\|string is not subtype of native type array\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/clinical_rules.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$arr with type string is incompatible with native type array\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/htmlspecialchars.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$id with type string is incompatible with native type int\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/pnotes.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$target with type mixed is not subtype of native type string\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/BillingProcessor/BillingClaim.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$factory with type Doctrine\\\\DBAL\\\\Connection is incompatible with native type Closure\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Database/ConnectionManager.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$periodStart with type DateTime\\|null is not subtype of native type DateTime\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/ORDataObject/ContactAddress.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$cols with type mixed is not subtype of native type int\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Controllers/Interface/Forms/Observation/ObservationController.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$component with type string is incompatible with native type array\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Events/CDA/CDAPostParseEvent.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$components with type string is incompatible with native type array\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Events/CDA/CDAPreParseEvent.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$formName with type mixed is not subtype of native type string\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Events/Encounter/LoadEncounterFormFilterEvent.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$formname with type mixed is not subtype of native type string\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Events/Encounter/LoadEncounterFormFilterEvent.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$pageName with type mixed is not subtype of native type string\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Events/Encounter/LoadEncounterFormFilterEvent.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$patientData with type mixed is not subtype of native type array\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Events/Patient/BeforePatientCreatedEvent.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$patientData with type mixed is not subtype of native type array\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Events/Patient/PatientBeforeCreatedAuxEvent.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$patientData with type mixed is not subtype of native type array\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Events/Patient/PatientCreatedEvent.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$data with type mixed is not subtype of native type array\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/PaymentProcessing/Rainforest/EncounterData.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$data with type mixed is not subtype of native type array\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/PaymentProcessing/Rainforest/Metadata.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$data with type mixed is not subtype of native type array\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/PaymentProcessing/Recorder.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$fhirResource with type array is incompatible with native type OpenEMR\\\\FHIR\\\\R4\\\\FHIRResource\\\\FHIRDomainResource\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirPatientService.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$fhirResource with type array is incompatible with native type OpenEMR\\\\FHIR\\\\R4\\\\FHIRResource\\\\FHIRDomainResource\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirPractitionerService.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$resource with type array is incompatible with native type OpenEMR\\\\FHIR\\\\R4\\\\FHIRResource\\\\FHIRDomainResource\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirProvenanceService.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$statusField with type mixed is not subtype of native type OpenEMR\\\\Services\\\\Search\\\\ISearchField\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirSpecimenService.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$fhirResource with type array is incompatible with native type OpenEMR\\\\FHIR\\\\R4\\\\FHIRResource\\\\FHIRDomainResource\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/Organization/FhirOrganizationFacilityService.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$query with type mixed is not subtype of native type array\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/ImmunizationService.php',
];
$ignoreErrors[] = [
    'message' => '#^PHPDoc tag @param for parameter \\$loginLocation with type array\\|null is incompatible with native type string\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Api/AuthorizationGrantFlowTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
