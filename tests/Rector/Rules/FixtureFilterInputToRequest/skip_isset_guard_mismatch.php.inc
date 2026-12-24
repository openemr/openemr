<?php

// The guard checks another key, so it is not the read's own null check.
$other = isset($_GET['a']) ? filter_input(INPUT_GET, 'b') : '';
// The guard checks another superglobal.
$source = isset($_POST['a']) ? filter_input(INPUT_GET, 'a') : '';
// A guard over several values, or over a computed key, needs a person to look.
$pair = isset($_GET['a'], $_GET['b']) ? filter_input(INPUT_GET, 'a') : '';
$dynamic = isset($_GET[$key]) ? filter_input(INPUT_GET, $key) : '';
// A validating filter returns an int, not the string.
$id = isset($_GET['id']) ? filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) : 0;
// The branch is not the read itself.
$wrapped = isset($_GET['a']) ? trim(filter_input(INPUT_GET, 'a')) : '';

?>
