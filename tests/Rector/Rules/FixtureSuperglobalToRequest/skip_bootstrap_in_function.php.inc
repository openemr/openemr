<?php

function loadOpenEmr(): void
{
    require_once('../globals.php');
}

$mode = $_GET['mode'] ?? 'view';

?>
