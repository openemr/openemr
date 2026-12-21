<?php

namespace OpenEMR\Tests\Rector\Fixture;

function callSubject($reader)
{
    if ($reader->next() === 'a') {
        $value = 'first';
    } elseif ($reader->next() === 'b') {
        $value = 'second';
    } else {
        $value = 'other';
    }

    return $value;
}

?>
