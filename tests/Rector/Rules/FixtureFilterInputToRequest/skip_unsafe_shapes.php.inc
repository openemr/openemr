<?php

// No fallback: false and null keep separate meanings for the caller.
$bare = filter_input(INPUT_GET, 'bare');
// A validating filter returns an int, not the string.
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
// Arrays, server values and dynamic keys need a person to look.
$list = filter_input(INPUT_POST, 'list', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY) ?? [];
$method = filter_input(INPUT_SERVER, 'REQUEST_METHOD') ?: 'GET';
$dynamic = filter_input(INPUT_GET, $key) ?? '';
$named = filter_input(type: INPUT_GET, var_name: 'named') ?? '';
// A full ternary tests the call; it does not use it as the value.
$full = filter_input(INPUT_GET, 'full') ? 'yes' : 'no';
// A first-class callable is a Closure, not a read.
$reader = filter_input(...) ?? null;

?>
