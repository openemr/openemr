<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Unary operation "\\-" on mixed results in an error\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/appointments.inc.php',
];
$ignoreErrors[] = [
    'message' => '#^Unary operation "\\-" on mixed results in an error\\.$#',
    'count' => 5,
    'path' => __DIR__ . '/../../library/classes/fpdf/fpdf.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
