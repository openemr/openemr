<?php

require_once('../globals.php');

$key = 'name';
$dynamic = $_POST[$key];
$whole = $_POST;
$interpolated = "Hello {$_GET['name']}";
$merged = $_REQUEST['any'];
$host = $_SERVER['HTTP_HOST'];
if (isset($_GET['a'], $_GET['b'])) {
    exit;
}

function readsInFunction()
{
    return $_POST['field'];
}

class ReadsInClass
{
    public function field()
    {
        return $_POST['field'];
    }
}

?>
