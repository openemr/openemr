<?php

namespace OpenEMR\Tests\Rector\Fixture;

function check(int $count, int $limit, string $name, bool $first): bool
{
    $other = $first ? 'left' : 'right';
    return $count == $limit || $name == $other;
}

?>
