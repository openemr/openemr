<?php

namespace OpenEMR\Tests\Rector\Fixture;

function innerComment($type)
{
    if ($type === 'a') {
        // explain the first case
        $value = 'first';
    } elseif ($type === 'b') {
        $value = 'second';
    } else {
        $value = 'other';
    }

    return $value;
}

?>
