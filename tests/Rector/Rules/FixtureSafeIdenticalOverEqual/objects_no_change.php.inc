<?php

namespace OpenEMR\Tests\Rector\Fixture;

function check(\DateTimeImmutable $a, \DateTimeImmutable $b): bool
{
    return $a == $b;
}

?>
