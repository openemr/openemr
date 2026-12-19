<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Fetching deprecated class constant DEBUG of class Monolog\\\\Logger\\:
Use \\\\Monolog\\\\Level\\:\\:Debug$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Logging/SystemLogger.php',
];
$ignoreErrors[] = [
    'message' => '#^Fetching deprecated class constant WARNING of class Monolog\\\\Logger\\:
Use \\\\Monolog\\\\Level\\:\\:Warning$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Logging/SystemLogger.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
