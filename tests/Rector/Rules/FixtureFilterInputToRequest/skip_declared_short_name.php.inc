<?php

namespace OpenEMR\Tests\Rector\Fixture;

// The file declares its own InputString, so importing ours would clash.
final class InputString
{
}

function declared(): string
{
    return filter_input(INPUT_GET, 'mode') ?? '';
}

?>
