<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Method OpenEMR\\\\Installer\\\\Installer\\:\\:escapeCollateName\\(\\) throws exception Throwable but the PHPDoc contains @throws void\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/Installer.class.php',
];
$ignoreErrors[] = [
    'message' => '#^Method OpenEMR\\\\Installer\\\\Installer\\:\\:escapeDatabaseName\\(\\) throws exception Throwable but the PHPDoc contains @throws void\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../library/classes/Installer.class.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
