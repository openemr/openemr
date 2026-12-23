<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Function collect_codetypes not found\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/view.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
