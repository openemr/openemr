<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Property Comlink\\\\OpenEMR\\\\Modules\\\\TeleHealthModule\\\\Services\\\\TelehealthConfigurationVerifier\\:\\:\\$httpClient is never read, only written\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/Services/TelehealthConfigurationVerifier.php',
];
$ignoreErrors[] = [
    'message' => '#^Property ClinicalType\\:\\:\\$_title is never read, only written\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/ClinicalTypes/ClinicalType.php',
];
$ignoreErrors[] = [
    'message' => '#^Property OpenEMR\\\\Common\\\\Auth\\\\AuthUtils\\:\\:\\$otherAuth is never read, only written\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Auth/AuthUtils.php',
];
$ignoreErrors[] = [
    'message' => '#^Property OpenEMR\\\\PaymentProcessing\\\\Rainforest\\\\Api\\:\\:\\$platformId is never read, only written\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/PaymentProcessing/Rainforest/Api.php',
];
$ignoreErrors[] = [
    'message' => '#^Static property OpenEMR\\\\Tests\\\\E2e\\\\NotificationCronEmailTest\\:\\:\\$functionsLoaded is never read, only written\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/E2e/NotificationCronEmailTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
