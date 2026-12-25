<?php

namespace OpenEMR\Tests\Rector\Fixture;

function caseDiffers(string $value, string|false $RAW): ?string
{
    $raw = base64_decode($value, true);
    if ($RAW === false) {
        return null;
    }

    return $raw;
}
