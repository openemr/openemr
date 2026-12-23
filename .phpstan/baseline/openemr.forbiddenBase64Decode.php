<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Use ParagonIE\\\\ConstantTime\\\\Base64\\:\\:decode\\(\\) instead of base64_decode\\(\\), which returns false on bad input in strict mode and silently drops invalid characters otherwise\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/forms/eye_mag/save.php',
];
$ignoreErrors[] = [
    'message' => '#^Use ParagonIE\\\\ConstantTime\\\\Base64\\:\\:decode\\(\\) instead of base64_decode\\(\\), which returns false on bad input in strict mode and silently drops invalid characters otherwise\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Controller/EtherFaxActions.php',
];
$ignoreErrors[] = [
    'message' => '#^Use ParagonIE\\\\ConstantTime\\\\Base64\\:\\:decode\\(\\) instead of base64_decode\\(\\), which returns false on bad input in strict mode and silently drops invalid characters otherwise\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Controller/RCFaxClient.php',
];
$ignoreErrors[] = [
    'message' => '#^Use ParagonIE\\\\ConstantTime\\\\Base64\\:\\:decode\\(\\) instead of base64_decode\\(\\), which returns false on bad input in strict mode and silently drops invalid characters otherwise\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-faxsms/src/Controller/SignalWireClient.php',
];
$ignoreErrors[] = [
    'message' => '#^Use ParagonIE\\\\ConstantTime\\\\Base64\\:\\:decode\\(\\) instead of base64_decode\\(\\), which returns false on bad input in strict mode and silently drops invalid characters otherwise\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../interface/modules/custom_modules/oe-module-medex/src/Installer.php',
];
$ignoreErrors[] = [
    'message' => '#^Use ParagonIE\\\\ConstantTime\\\\Base64\\:\\:decode\\(\\) instead of base64_decode\\(\\), which returns false on bad input in strict mode and silently drops invalid characters otherwise\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Encryption/Storage/PlaintextKeyOnDisk.php',
];
$ignoreErrors[] = [
    'message' => '#^Use ParagonIE\\\\ConstantTime\\\\Base64\\:\\:decode\\(\\) instead of base64_decode\\(\\), which returns false on bad input in strict mode and silently drops invalid characters otherwise\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../tests/Tests/Isolated/Forms/EyeMag/ReportRendererTest.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
