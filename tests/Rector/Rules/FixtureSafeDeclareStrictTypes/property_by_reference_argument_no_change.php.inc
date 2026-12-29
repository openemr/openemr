<?php

/**
 * Header
 */

namespace OpenEMR\Tests\Rector\Fixture;

final class Counter
{
    public int $count = 0;
    /** @var array<int> */
    public static array $all = [];

    public function go(): void
    {
        fill(self::$all);
    }
}

/**
 * @param array<int> $into
 */
function fill(array &$into): void
{
    $into[] = 1;
}
