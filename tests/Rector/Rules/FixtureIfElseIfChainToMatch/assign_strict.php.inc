<?php

namespace OpenEMR\Tests\Rector\Fixture;

function label($type)
{
    if ($type === 'a' || $type === 'b') {
        $label = 'first';
    } elseif ('c' === $type) {
        $label = 'second';
    } elseif (in_array($type, ['d', 'e'], true)) {
        $label = 'third';
    } else {
        $label = 'other';
    }

    return $label;
}

?>
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function label($type)
{
    $label = match ($type) {
        'a', 'b' => 'first',
        'c' => 'second',
        'd', 'e' => 'third',
        default => 'other',
    };

    return $label;
}

?>
