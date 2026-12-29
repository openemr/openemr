<?php

namespace OpenEMR\Tests\Rector\Fixture;

function multiStatement($type)
{
    if ($type === 'a') {
        log_it($type);
        $value = 'first';
    } elseif ($type === 'b') {
        $value = 'second';
    } else {
        $value = 'other';
    }

    return $value;
}

?>
