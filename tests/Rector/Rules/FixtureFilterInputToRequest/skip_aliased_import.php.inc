<?php

namespace OpenEMR\Tests\Rector\Fixture;

use OpenEMR\Common\Http\CurrentRequest as RequestContext;

// CurrentRequest is imported only under an alias, so its short name is unbound.
function aliased(): string
{
    return filter_input(INPUT_GET, 'mode') ?: RequestContext::get()->getMethod();
}

?>
