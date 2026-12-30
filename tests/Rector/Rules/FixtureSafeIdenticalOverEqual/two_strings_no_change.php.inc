<?php

namespace OpenEMR\Tests\Rector\Fixture;

// Two numeric strings compare as numbers ("00123" == "123"), so this must stay loose.
function check(string $account, string $expected): bool
{
    return strtoupper(trim($account)) == strtoupper(trim($expected));
}

?>
