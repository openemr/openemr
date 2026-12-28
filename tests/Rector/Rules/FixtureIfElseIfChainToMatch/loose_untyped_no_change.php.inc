<?php

namespace OpenEMR\Tests\Rector\Fixture;

function looseUntyped($key)
{
    if ($key == 'alpha') {
        $value = 1;
    } elseif ($key == 'beta') {
        $value = 2;
    } else {
        $value = 3;
    }

    return $value;
}

?>
