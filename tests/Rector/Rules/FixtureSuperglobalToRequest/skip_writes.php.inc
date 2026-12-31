<?php

require_once('../globals.php');

[$_GET['a'], $b] = [1, 2];
$get = $_GET['mode'];

unset($_POST['process']);
$post = $_POST['mode'];

$ref = &$_COOKIE['theme'];
$cookie = $_COOKIE['theme'];

?>
