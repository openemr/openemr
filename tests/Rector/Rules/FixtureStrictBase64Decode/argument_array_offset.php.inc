<?php

namespace OpenEMR\Tests\Rector\Fixture;

/**
 * @param array<string, string> $row
 */
function decodeRow(array $row, \ArrayAccess $bag): ?string
{
    $raw = base64_decode($row['value'], true);
    if ($raw === false) {
        return null;
    }
    $other = base64_decode($bag['value'], true);
    if ($other === false) {
        return null;
    }

    return $raw . $other;
}
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

/**
 * @param array<string, string> $row
 */
function decodeRow(array $row, \ArrayAccess $bag): ?string
{
    try {
        $raw = \ParagonIE\ConstantTime\Base64::decode($row['value'], true);
    } catch (\RangeException) {
        return null;
    }
    $other = base64_decode($bag['value'], true);
    if ($other === false) {
        return null;
    }

    return $raw . $other;
}
