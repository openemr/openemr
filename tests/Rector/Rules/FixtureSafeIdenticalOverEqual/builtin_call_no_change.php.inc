<?php

namespace OpenEMR\Tests\Rector\Fixture;

/**
 * @param non-empty-list<int> $values
 */
function check(array $values): bool
{
    return array_pop($values) == 1;
}

?>
