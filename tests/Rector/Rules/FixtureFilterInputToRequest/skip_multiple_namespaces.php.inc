<?php

// Rector reports only root-level imports when a file has several namespace blocks.
namespace OpenEMR\Tests\Rector\Fixture\First {
    use Vendor\Http\InputString;

    function first(): string
    {
        return filter_input(INPUT_GET, 'mode') ?? InputString::DEFAULT;
    }
}

namespace OpenEMR\Tests\Rector\Fixture\Second {
    function second(): string
    {
        return filter_input(INPUT_GET, 'mode') ?? '';
    }
}

?>
