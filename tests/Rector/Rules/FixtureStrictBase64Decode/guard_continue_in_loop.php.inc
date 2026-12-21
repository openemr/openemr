<?php

namespace OpenEMR\Tests\Rector\Fixture;

/**
 * @param list<string> $rows
 * @return list<string>
 */
function decodeAll(array $rows): array
{
    $decoded = [];
    foreach ($rows as $row) {
        $comment = base64_decode($row, true);
        if ($comment === false) {
            continue;
        }
        $decoded[] = $comment;
    }

    return $decoded;
}
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

/**
 * @param list<string> $rows
 * @return list<string>
 */
function decodeAll(array $rows): array
{
    $decoded = [];
    foreach ($rows as $row) {
        try {
            $comment = \ParagonIE\ConstantTime\Base64::decode($row, true);
        } catch (\RangeException) {
            continue;
        }
        $decoded[] = $comment;
    }

    return $decoded;
}
