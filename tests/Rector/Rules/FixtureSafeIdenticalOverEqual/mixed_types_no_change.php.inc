<?php

namespace OpenEMR\Tests\Rector\Fixture;

function check(int $count, string $text, ?int $maybe, $untyped): bool
{
    return $count == $text || $maybe == 1 || $untyped == 'x';
}

?>
