<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Call to method getView\\(\\) of deprecated class Laminas\\\\View\\\\Helper\\\\AbstractHelper\\:
Since 2\\.40\\.0\\. This class will be remove in 3\\.0 without replacement\\. View helpers should be constructed
            with their dependencies, therefore the setters and getters here become irrelevant\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/zend_modules/module/Application/src/Application/Helper/SendToHieHelper.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to method __construct\\(\\) of deprecated class Lcobucci\\\\JWT\\\\Validation\\\\Constraint\\\\LooseValidAt\\:
Deprecated since v5\\.7, please use \\{@see PermissiveValidAt\\} instead\\.
            Accepting tokens without the "exp" claim leads to tokens that never expire
            \\(CWE\\-613\\: Insufficient Session Expiration\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Auth/Oidc/Token/OidcTokenValidator.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to method __construct\\(\\) of deprecated class Lcobucci\\\\JWT\\\\Validation\\\\Constraint\\\\LooseValidAt\\:
Deprecated since v5\\.7, please use \\{@see PermissiveValidAt\\} instead\\.
            Accepting tokens without the "exp" claim leads to tokens that never expire
            \\(CWE\\-613\\: Insufficient Session Expiration\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Auth/OpenIDConnect/JWT/JsonWebKeyParser.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to method __construct\\(\\) of deprecated class Ramsey\\\\Uuid\\\\Generator\\\\CombGenerator\\:
Please migrate to \\{@link https\\://uuid\\.ramsey\\.dev/en/stable/rfc4122/version7\\.html Version 7, Unix Epoch Time UUIDs\\}\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Common/Uuid/UuidRegistry.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to method __construct\\(\\) of deprecated class Lcobucci\\\\JWT\\\\Validation\\\\Constraint\\\\LooseValidAt\\:
Deprecated since v5\\.7, please use \\{@see PermissiveValidAt\\} instead\\.
            Accepting tokens without the "exp" claim leads to tokens that never expire
            \\(CWE\\-613\\: Insufficient Session Expiration\\)\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Services/JWTClientAuthenticationService.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
