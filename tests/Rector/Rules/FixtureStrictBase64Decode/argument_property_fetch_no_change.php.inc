<?php

namespace OpenEMR\Tests\Rector\Fixture;

function decodeField(object $input): ?string
{
    $raw = base64_decode($input->encoded, true);
    if ($raw === false) {
        return null;
    }

    return $raw;
}
