<?php

namespace OpenEMR\Tests\Rector\Fixture;

function offsetOnArray(array $row)
{
    if ($row['type'] === 'a') {
        $value = 'first';
    } elseif ($row['type'] === 'b') {
        $value = 'second';
    } else {
        $value = 'other';
    }

    return $value;
}

?>
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function offsetOnArray(array $row)
{
    $value = match ($row['type']) {
        'a' => 'first',
        'b' => 'second',
        default => 'other',
    };

    return $value;
}

?>
