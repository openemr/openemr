<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated method act\\(\\) of class OpenEMR\\\\Core\\\\Controller\\:
Use dispatch\\(\\) instead for order\\-independent routing\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../controller.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated method getDbalConnection\\(\\) of class OpenEMR\\\\BC\\\\Database\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/calendar/includes/pnAPI.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated method getGlobalSettingSectionConfiguration\\(\\) of class OpenEMR\\\\Modules\\\\WenoModule\\\\WenoGlobalConfig\\:
Left for legacy purposes and replaced by installation set up\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/src/Bootstrap.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated method act\\(\\) of class OpenEMR\\\\Core\\\\Controller\\:
Use dispatch\\(\\) instead for order\\-independent routing\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/RestControllers/ControllerRoutingTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
