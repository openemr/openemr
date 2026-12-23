<?php

namespace OpenEMR\Tests\Rector\Fixture;

function duplicateValue($type)
{
    if ($type === 'a') {
        $value = 'first';
    } elseif ($type === 'a' || $type === 'b') {
        $value = 'second';
    } else {
        $value = 'other';
    }

    return $value;
}

?>
