<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Unary operation "\\-" on mixed results in an error\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/appointments.inc.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
