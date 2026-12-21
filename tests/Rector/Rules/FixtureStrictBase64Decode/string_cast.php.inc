<?php

namespace OpenEMR\Tests\Rector\Fixture;

function jwtClaims(string $segment): mixed
{
    return json_decode((string) base64_decode(strtr($segment, '-_', '+/'), true), true);
}
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function jwtClaims(string $segment): mixed
{
    return json_decode(\ParagonIE\ConstantTime\Base64::decode(strtr($segment, '-_', '+/'), true), true);
}
