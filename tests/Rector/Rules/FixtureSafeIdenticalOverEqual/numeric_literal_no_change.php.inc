<?php

namespace OpenEMR\Tests\Rector\Fixture;

// "0.00" == "0" is true, so these must stay loose.
function check(string $balance, string $active): bool
{
    return $balance != "0" && $active == '1' && $balance != ' 1e3';
}

?>
