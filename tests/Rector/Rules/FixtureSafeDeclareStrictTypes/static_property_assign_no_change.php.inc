<?php

/**
 * Header
 */

namespace OpenEMR\Tests\Rector\Fixture;

final class Version
{
    public static string $label = '';

    public static function set(): void
    {
        self::$label = 5;
    }
}
