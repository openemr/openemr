<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Variable static method call on ModuleManagerListener\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-dashboard-context/ModuleManagerListener.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable static method call on ModuleManagerListener\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/ModuleManagerListener.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable static method call on ModuleManagerListener\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-medex/ModuleManagerListener.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable static method call on ModuleManagerListener\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-prior-authorizations/ModuleManagerListener.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable static method call on ModuleManagerListener\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/ModuleManagerListener.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable static method call on OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\Comparison\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cqm/Cql/IntervalGoldenTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable static method call on OpenEMR\\\\Cqm\\\\Cql\\\\Util\\\\CqlMath\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cqm/Cql/IntervalGoldenTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable static method call on OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\Comparison\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cqm/Cql/TemporalGoldenTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Variable static method call on OpenEMR\\\\Cqm\\\\Cql\\\\Types\\\\Comparison\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Cqm/Cql/UnitsGoldenTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
