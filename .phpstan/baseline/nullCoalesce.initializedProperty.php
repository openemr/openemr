<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Property OpenEMR\\\\Tests\\\\Api\\\\InsufficientScopeDenyApiTest\\:\\:\\$seededPatient on left side of \\?\\? is not nullable nor uninitialized\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tests/Tests/Api/InsufficientScopeDenyApiTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
