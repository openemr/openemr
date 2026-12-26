<?php declare(strict_types = 1);

$ignoreErrors = [];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated method fromArray\\(\\) of class Laminas\\\\Code\\\\Generator\\\\DocBlockGenerator\\:
this API is deprecated, and will be removed in the next major release\\. Please
            use the other constructors of this class instead\\.$#',
    'count' => 2,
    'path' => __DIR__ . '/../../src/Cqm/Generator.php',
];
$ignoreErrors[] = [
    'message' => '#^Call to deprecated method fromArray\\(\\) of class Laminas\\\\Code\\\\Generator\\\\FileGenerator\\:
this API is deprecated, and will be removed in the next major release\\. Please
            use the other constructors of this class instead\\.$#',
    'count' => 1,
    'path' => __DIR__ . '/../../src/Cqm/Generator.php',
];

return ['parameters' => ['ignoreErrors' => $ignoreErrors]];
