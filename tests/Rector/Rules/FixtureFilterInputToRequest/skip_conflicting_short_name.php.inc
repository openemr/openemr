<?php

namespace OpenEMR\Tests\Rector\Fixture;

use Vendor\Http\InputString;

// The short name InputString already names another class here.
function conflicting(): string
{
    return filter_input(INPUT_GET, 'mode') ?: InputString::DEFAULT;
}

?>
