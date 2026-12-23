<?php

namespace OpenEMR\Tests\Rector\Fixture;

function differentTargets($type)
{
    if ($type === 'a') {
        $first = 'first';
    } elseif ($type === 'b') {
        $second = 'second';
    } else {
        $first = 'other';
    }

    return [$first ?? null, $second ?? null];
}

?>
