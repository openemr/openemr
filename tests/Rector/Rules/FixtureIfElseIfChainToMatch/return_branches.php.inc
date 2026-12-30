<?php

namespace OpenEMR\Tests\Rector\Fixture;

function code(int $level): string
{
    if ($level === 1) {
        return 'low';
    } elseif ($level === 2) {
        return 'high';
    } else {
        return 'unknown';
    }
}

?>
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function code(int $level): string
{
    return match ($level) {
        1 => 'low',
        2 => 'high',
        default => 'unknown',
    };
}

?>
