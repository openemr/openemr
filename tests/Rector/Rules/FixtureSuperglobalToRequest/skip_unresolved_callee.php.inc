<?php

require_once('../globals.php');

$normalize = $normalizers['trim'];
$normalize($_GET['name']);
$name = $_GET['name'];

$service->{$method}($_POST['id']);
$id = $_POST['id'];

?>
