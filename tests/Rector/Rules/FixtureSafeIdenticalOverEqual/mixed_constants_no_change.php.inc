<?php

namespace OpenEMR\Tests\Rector\Fixture;

function check(string $value, bool $first): bool
{
    $other = $first ? 'none' : '0';
    return $value == $other;
}

?>
