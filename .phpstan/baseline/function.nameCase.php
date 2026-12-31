<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Call to function convertWeightToUs\\(\\) with incorrect case\\: convertWeightToUS$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/forms/vitals/growthchart/chart.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to function header\\(\\) with incorrect case\\: Header$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/login/login.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to function getFacility\\(\\) with incorrect case\\: getfacility$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/main/calendar/modules/PostCalendar/pnuserapi.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to function header\\(\\) with incorrect case\\: Header$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-weno/templates/weno_users.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to function ctGenCbox\\(\\) with incorrect case\\: ctGenCBox$#',
    'count' => 12,
    'path' => __DIR__ . '/../../interface/super/edit_list.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to function define\\(\\) with incorrect case\\: DEFINE$#',
    'count' => 7,
    'path' => __DIR__ . '/../../portal/account/index_reset.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to function header\\(\\) with incorrect case\\: Header$#',
    'count' => 2,
    'path' => __DIR__ . '/../../portal/index.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to function getPatientAge\\(\\) with incorrect case\\: getpatientAge$#',
    'count' => 1,
    'path' => __DIR__ . '/../../sites/default/LBF/LBFathbf.plugin.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to function getPatientAge\\(\\) with incorrect case\\: getpatientAge$#',
    'count' => 1,
    'path' => __DIR__ . '/../../sites/default/LBF/LBFvbf.plugin.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
