<?php

namespace OpenEMR\Tests\Rector\Fixture;

function lenient(string $value, bool $strict): string|false
{
    $loose = base64_decode($value);
    $explicitLoose = (string) base64_decode($value, false);
    $dynamic = base64_decode($value, $strict);
    if ($dynamic === false) {
        return false;
    }

    return $loose . $explicitLoose . $dynamic;
}
