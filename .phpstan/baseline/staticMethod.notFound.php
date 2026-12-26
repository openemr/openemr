<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Call to an undefined static method Lcobucci\\\\JWT\\\\Token\\\\Builder\\:\\:new\\(\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Auth/OpenIDConnect/OEIdTokenResponse.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to an undefined static method Lcobucci\\\\JWT\\\\Token\\\\Builder\\:\\:new\\(\\)\\.$#',
    'count' => 3,
    'path' => __DIR__ . '/../../tests/Tests/Api/AuthorizationLogoutTest.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to an undefined static method Lcobucci\\\\JWT\\\\Token\\\\Builder\\:\\:new\\(\\)\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../tests/Tests/Api/OAuth2AttackScenarioTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
