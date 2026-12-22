<?php

namespace OpenEMR\Tests\Rector\Fixture;

function jwtClaims(string $segment): mixed
{
    return json_decode((string) base64_decode(strtr($segment, '-_', '+/'), true), true);
}
