<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Trait OpenEMR\\\\Services\\\\Qrda\\\\Helpers\\\\AggregateObject is used zero times and is not analysed\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/Qrda/Helpers/AggregateObject.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
