<?php

namespace OpenEMR\Tests\Rector\Fixture;

function decodeOrThrow(string $encoded): string
{
    $key = base64_decode(substr($encoded, 3), strict: true);
    if (false === $key) {
        throw new \UnexpectedValueException('Key found, malformed');
    }

    return $key;
}
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function decodeOrThrow(string $encoded): string
{
    try {
        $key = \ParagonIE\ConstantTime\Base64::decode(substr($encoded, 3), true);
    } catch (\RangeException) {
        throw new \UnexpectedValueException('Key found, malformed');
    }
    return $key;
}
