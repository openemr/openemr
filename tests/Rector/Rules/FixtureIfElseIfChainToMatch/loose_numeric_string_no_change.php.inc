<?php

namespace OpenEMR\Tests\Rector\Fixture;

function looseNumeric(string $key)
{
    if ($key == '1') {
        $value = 'one';
    } elseif ($key == 'two') {
        $value = 'two';
    } else {
        $value = 'other';
    }

    return $value;
}

?>
