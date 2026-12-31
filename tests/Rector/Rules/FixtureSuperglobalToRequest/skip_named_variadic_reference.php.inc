<?php

require_once('../globals.php');

function normalizeFields(string|array|null &...$values): void
{
}

normalizeFields(name: $_GET['name']);
$name = $_GET['name'];

?>
