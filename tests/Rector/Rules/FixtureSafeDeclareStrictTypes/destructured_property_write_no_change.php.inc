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
        [$this->count] = [5];
    }
}
