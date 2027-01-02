<?php

require_once('../globals.php');

$ids = $_POST['ids'] ?? [];
$codes = $_POST['codes'] ?: [];
$types = isset($_POST['types']) ? $_POST['types'] : [];
$names = empty($_POST['names']) ? array() : $_POST['names'];
$none = $_GET['units'] === [];
$total = array_sum($_GET['amounts']);

?>
