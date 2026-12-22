<?php

// A declaration in a block that never runs still clashes with an import.
if (false) {
    class CurrentRequest
    {
    }
}

$mode = filter_input(INPUT_GET, 'mode') ?? '';

?>
