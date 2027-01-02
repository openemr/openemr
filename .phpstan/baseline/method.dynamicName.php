<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Variable method call on object\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/vitals/C_FormVitals.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on \\$this\\(OpenEMR\\\\Modules\\\\FaxSMS\\\\Controller\\\\AppDispatch\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Controller/AppDispatch.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on \\$this\\(ESign\\\\AbstractController\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/ESign/Abstract/Controller.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\Billing\\\\InsuranceCompanyController\\|OpenEMR\\\\Billing\\\\InsuranceNumbersController\\|OpenEMR\\\\Billing\\\\X12PartnerController\\|OpenEMR\\\\Core\\\\PracticeSettingsController\\|OpenEMR\\\\Documents\\\\Categories\\\\DocumentCategoryController\\|OpenEMR\\\\Documents\\\\DocumentController\\|OpenEMR\\\\Hl7\\\\Hl7Controller\\|OpenEMR\\\\Patient\\\\PatientFinderController\\|OpenEMR\\\\Rx\\\\PharmacyController\\|OpenEMR\\\\Rx\\\\PrescriptionController\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/Controller.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on object\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/Controller.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on mixed\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../library/classes/class.Parser_HL7v2.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\ClinicalDecisionRules\\\\Interface\\\\BaseController\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/ClinicalDecisionRules/Interface/ActionRouter.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on \\$this\\(OpenEMR\\\\Common\\\\Forms\\\\FormVitals\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Forms/FormVitals.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\Common\\\\Http\\\\OeHttpRequest\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Http/OeHttp.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on object\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Http/OeHttpResponse.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on \\$this\\(OpenEMR\\\\Common\\\\ORDataObject\\\\ORDataObject\\)\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../src/Common/ORDataObject/ORDataObject.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on mixed\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Common/ORDataObject/ORDataObject.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on object\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Core/Routing/ZendModuleConfigLoader.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on Laminas\\\\Mvc\\\\Controller\\\\AbstractActionController\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Core/Routing/ZendModuleControllerResolver.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\CqlTemporal\\|OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\Interval\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Engine/Evaluator.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\Quantity\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Engine/Evaluator.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\CqlDate\\|OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\CqlDateTime\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Types/Comparison.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\Quantity\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Types/Comparison.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\Uncertainty\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Types/Comparison.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\CqlTemporal\\|OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\Quantity\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Cql/Types/Uncertainty.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on \\$this\\(OpenEMR\\\\FHIR\\\\R4\\\\FHIRResourceContainer\\)\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/FHIR/R4/FHIRResourceContainer.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on object\\.$#',
    'count' => 7,
    'path' => __DIR__ . '/../../src/FHIR/R4/PHPFHIRResponseParser.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\FHIR\\\\R4\\\\FHIRResource\\\\FHIRDomainResource\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/FHIR/SMART/ResourceConstraintFilterer.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on \\$this\\(OpenEMR\\\\Menu\\\\MenuRole\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Menu/MenuRole.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on \\$this\\(OpenEMR\\\\Services\\\\Cda\\\\CdaTemplateParse\\)\\.$#',
    'count' => 6,
    'path' => __DIR__ . '/../../src/Services/Cda/CdaTemplateParse.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\Interval\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cqm/Cql/IntervalGoldenTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\CqlTemporal\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cqm/Cql/TemporalGoldenTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\Uncertainty\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cqm/Cql/TemporalGoldenTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on OpenEMR\\\\Common\\\\Forms\\\\FormVitals\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Unit/Common/Forms/FormVitalsTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable method call on mixed\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Unit/Common/Forms/FormVitalsTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
