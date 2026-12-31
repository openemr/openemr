<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Property OpenEMR\\\\Services\\\\FHIR\\\\FhirProcedureService\\:\\:\\$procedureService is unused\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirProcedureService.php',
];
$ignoreErrors[] = [
    'message' => '#^Property OpenEMR\\\\Services\\\\FHIR\\\\FhirProvenanceService\\:\\:\\$accessTokenScopes is unused\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/FHIR/FhirProvenanceService.php',
];
$ignoreErrors[] = [
    'message' => '#^Property OpenEMR\\\\Tests\\\\Api\\\\GroupExportFhirApiTest\\:\\:\\$fhirFixture is unused\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Api/GroupExportFhirApiTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Property OpenEMR\\\\Tests\\\\Api\\\\GroupExportFhirApiTest\\:\\:\\$fhirPatientController is unused\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Api/GroupExportFhirApiTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Property OpenEMR\\\\Tests\\\\Api\\\\GroupExportFhirApiTest\\:\\:\\$fixtureManager is unused\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Api/GroupExportFhirApiTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Property OpenEMR\\\\Tests\\\\Api\\\\ProvenanceFhirApiTest\\:\\:\\$fhirFixture is unused\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Api/ProvenanceFhirApiTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Property OpenEMR\\\\Tests\\\\Api\\\\ProvenanceFhirApiTest\\:\\:\\$fhirPatientController is unused\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Api/ProvenanceFhirApiTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Property OpenEMR\\\\Tests\\\\Api\\\\ProvenanceFhirApiTest\\:\\:\\$fixtureManager is unused\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Api/ProvenanceFhirApiTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
