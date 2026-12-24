<?php

namespace OpenEMR\Tests\Rector\Fixture;

function argumentMayThrow(bool $fail): ?string
{
    $raw = base64_decode($fail ? throw new \RangeException('argument') : 'YQ==', true);
    if ($raw === false) {
        return null;
    }

    return $raw;
}
