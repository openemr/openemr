<?php

/**
 * Header
 */

namespace OpenEMR\Tests\Rector\Fixture;

final class Label implements \Stringable
{
    public function __toString(): string
    {
        return 'label';
    }
}

function takesString(string $value): void
{
}

takesString(new Label());
