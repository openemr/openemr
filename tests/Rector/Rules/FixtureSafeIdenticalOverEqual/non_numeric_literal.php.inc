<?php

namespace OpenEMR\Tests\Rector\Fixture;

function check(string $name): bool
{
    return $name == 'admin' || '..' != $name;
}

?>
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

function check(string $name): bool
{
    return $name === 'admin' || '..' !== $name;
}

?>
