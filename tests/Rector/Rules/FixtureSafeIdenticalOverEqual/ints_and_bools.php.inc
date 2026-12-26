<?php

namespace OpenEMR\Tests\Rector\Fixture;

function check(int $count, bool $flag, float $ratio): bool
{
    return $count == 1 && $flag == true && $ratio != 0.5 && $count != -2;
}

?>
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function check(int $count, bool $flag, float $ratio): bool
{
    return $count === 1 && $flag === true && $ratio !== 0.5 && $count !== -2;
}

?>
