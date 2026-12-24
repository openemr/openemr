<?php

namespace OpenEMR\Tests\Rector\Fixture;

// null == "", null == 0 and null == false are true, and a value typed as
// string or int can still be null at runtime, so these must stay loose.
function check(string $name, int $count, bool $flag): bool
{
    return $name == '' || $count != 0 || $flag == false || $count == 0.0;
}

?>
