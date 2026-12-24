<?php

namespace OpenEMR\Tests\Rector\Fixture;

function differentSubjects($type, $mode)
{
    if ($type === 'a') {
        $value = 'first';
    } elseif ($mode === 'b') {
        $value = 'second';
    } else {
        $value = 'other';
    }

    return $value;
}

?>
