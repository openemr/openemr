<?php

/**
 * Header
 */

namespace OpenEMR\Tests\Rector\Fixture;

final class Version
{
    public string $count = '9';

    public function bump(): void
    {
        $this->count++;
    }
}
