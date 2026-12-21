<?php

namespace OpenEMR\Tests\Rector\Fixture;

function offsetOnObject(\ArrayAccess $reader)
{
    if ($reader['type'] === 'a') {
        $value = 'first';
    } elseif ($reader['type'] === 'b') {
        $value = 'second';
    } else {
        $value = 'other';
    }

    return $value;
}

?>
