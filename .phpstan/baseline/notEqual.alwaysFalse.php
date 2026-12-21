<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Loose comparison using \\!\\= between 1 and 1 will always evaluate to false\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Auth/AuthHash.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
