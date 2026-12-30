<?php

require_once('../globals.php');

$codes = [...$_GET['codes'], 'extra'];
$largest = max(...$_POST['sizes']);

?>
