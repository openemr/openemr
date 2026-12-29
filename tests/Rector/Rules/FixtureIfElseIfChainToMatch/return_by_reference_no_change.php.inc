<?php

namespace OpenEMR\Tests\Rector\Fixture;

function &pick(string $which, array &$first, array &$second, array &$other): array
{
    if ($which === 'a') {
        return $first;
    } elseif ($which === 'b') {
        return $second;
    } else {
        return $other;
    }
}

?>
