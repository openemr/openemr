<?php

namespace OpenEMR\Tests\Rector\Fixture;

function targetSideEffect(int $i, array $out): array
{
    if ($i === 0) {
        $out[$i++] = 1;
    } elseif ($i === 1) {
        $out[$i++] = 2;
    } else {
        $out[$i++] = 3;
    }

    return $out;
}

?>
