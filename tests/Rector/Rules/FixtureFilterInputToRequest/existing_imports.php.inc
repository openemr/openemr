<?php

namespace OpenEMR\Tests\Rector\Fixture;

use OpenEMR\Common\Http\CurrentRequest;

function mode(): string
{
    return filter_input(INPUT_GET, 'mode') ?: CurrentRequest::get()->getMethod();
}

?>
-----
<?php

namespace OpenEMR\Tests\Rector\Fixture;

use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Http\CurrentRequest;

function mode(): string
{
    return InputString::of(CurrentRequest::get()->query, 'mode') ?: CurrentRequest::get()->getMethod();
}

?>
