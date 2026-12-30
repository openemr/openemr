<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Property OpenEMR\\\\PaymentProcessing\\\\Rainforest\\\\Api\\:\\:\\$platformId is never read, only written\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/PaymentProcessing/Rainforest/Api.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
