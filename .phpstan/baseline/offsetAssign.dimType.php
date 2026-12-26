<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Cannot assign offset \'name\' to array\\|false\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../portal/report/document_downloads_action.php',
];
$ignoreErrors[] = [
    'message' => '#^Cannot assign new offset to list\\<string\\>\\|string\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Billing/EDI270.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
