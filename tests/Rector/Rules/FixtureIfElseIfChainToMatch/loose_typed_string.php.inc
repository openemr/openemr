<?php

namespace OpenEMR\Tests\Rector\Fixture;

function kind(string $key, array $params): array
{
    if ($key == 'alpha' || in_array($key, ['beta'])) {
        $params[$key] = 1;
    } elseif ($key == 'gamma') {
        $params[$key] = 2;
    } else {
        $params[$key] = 3;
    }

    return $params;
}

?>
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function kind(string $key, array $params): array
{
    $params[$key] = match ($key) {
        'alpha', 'beta' => 1,
        'gamma' => 2,
        default => 3,
    };

    return $params;
}

?>
