<?php

namespace OpenEMR\Tests\Rector\Fixture;

function singleIfElse($type)
{
    if ($type === 'a') {
        $value = 'first';
    } else {
        $value = 'other';
    }

    return $value;
}

?>
