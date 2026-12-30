<?php

namespace OpenEMR\Tests\Rector\Fixture;

function fallsThrough(string $value): string
{
    $raw = base64_decode($value, true);
    if ($raw === false) {
        $raw = '';
    }

    return $raw;
}
