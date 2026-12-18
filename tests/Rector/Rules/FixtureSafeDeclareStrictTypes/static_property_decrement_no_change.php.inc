<?php

/**
 * Header
 */

namespace OpenEMR\Tests\Rector\Fixture;

final class Version
{
    public static string $count = '9';

    public static function drop(): void
    {
        --self::$count;
    }
}
