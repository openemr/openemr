<?php

namespace OpenEMR\Tests\Rector\Fixture;

function check(bool $flag): bool
{
    return ($flag ? 1 : 2) == 3;
}

?>
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function check(bool $flag): bool
{
    return ($flag ? 1 : 2) === 3;
}

?>
