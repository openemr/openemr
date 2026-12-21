<?php

namespace OpenEMR\Tests\Rector\Fixture;

function noElse($type)
{
    $value = 'default';
    if ($type === 'a') {
        $value = 'first';
    } elseif ($type === 'b') {
        $value = 'second';
    }

    return $value;
}

?>
