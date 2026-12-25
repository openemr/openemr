<?php

namespace OpenEMR\Tests\Rector\Fixture;

// A missing key gives null at runtime, though its inferred type is one of the
// array's values.
function check(string $key): bool
{
    $ids = ['a' => 'first-id', 'b' => 'second-id'];
    $id = $ids[$key];
    return $id == '';
}

?>
