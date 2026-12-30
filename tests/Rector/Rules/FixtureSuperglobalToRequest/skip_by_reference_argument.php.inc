<?php

require_once('../globals.php');

settype($_GET['id'], 'int');
$id = $_GET['id'];

preg_match('/a/', 'abc', $_POST['matches']);
$other = $_POST['other'];

?>
