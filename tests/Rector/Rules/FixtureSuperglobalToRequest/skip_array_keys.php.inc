<?php

require_once('../globals.php');

$first = $_POST['ids'][0];
$all = $_POST['ids'];
foreach ($_GET['codes'] as $code) {
    echo text($code);
}
if (isset($_GET['codes']) && is_array($_GET['types'])) {
    $types = $_GET['types'];
}
$joined = implode(',', $_POST['names']);
$cast = (array) $_POST['list'];

?>
