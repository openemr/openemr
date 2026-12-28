<?php

namespace OpenEMR\Tests\Rector\Fixture;

function keepsSpacing(string $value): string
{
    $value = trim($value);

    $raw = base64_decode($value, true);
    if ($raw === false) {
        throw new \UnexpectedValueException('Could not decode');
    }

    return $raw;
}
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function keepsSpacing(string $value): string
{
    $value = trim($value);
    try {
        $raw = \ParagonIE\ConstantTime\Base64::decode($value, true);
    } catch (\RangeException) {
        throw new \UnexpectedValueException('Could not decode');
    }

    return $raw;
}
