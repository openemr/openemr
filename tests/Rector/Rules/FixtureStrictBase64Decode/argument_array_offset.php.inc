<?php

namespace OpenEMR\Tests\Rector\Fixture;

/**
 * @param array{value: string} $row
 * @param array<string, string> $map
 */
function decodeRow(array $row, array $map, \ArrayAccess $bag): ?string
{
    $raw = base64_decode($row['value'], true);
    if ($raw === false) {
        return null;
    }
    $mapped = base64_decode($map['value'], true);
    if ($mapped === false) {
        return null;
    }
    $other = base64_decode($bag['value'], true);
    if ($other === false) {
        return null;
    }

    return $raw . $mapped . $other;
}
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

/**
 * @param array{value: string} $row
 * @param array<string, string> $map
 */
function decodeRow(array $row, array $map, \ArrayAccess $bag): ?string
{
    try {
        $raw = \ParagonIE\ConstantTime\Base64::decode($row['value'], true);
    } catch (\RangeException) {
        return null;
    }
    $mapped = base64_decode($map['value'], true);
    if ($mapped === false) {
        return null;
    }
    $other = base64_decode($bag['value'], true);
    if ($other === false) {
        return null;
    }

    return $raw . $mapped . $other;
}
