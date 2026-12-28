<?php

namespace OpenEMR\Tests\Rector\Fixture;

function inArrayClassConstant(string $type)
{
    if (in_array($type, ['a', Choice::CODE], true)) {
        $value = 'first';
    } elseif ($type === 'b') {
        $value = 'second';
    } else {
        $value = 'other';
    }

    return $value;
}

?>
