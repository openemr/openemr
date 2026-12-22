<?php

namespace OpenEMR\Tests\Rector\Fixture;

function check(array $row): bool
{
    return $row['type'] == 'admin';
}

?>
