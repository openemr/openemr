<?php

require_once('../globals.php');

$_POST['date'] = date('Y-m-d');
$post = $_POST['other'];
$get = $_GET['mode'];

?>
-----
<?php

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;

require_once('../globals.php');

$_POST['date'] = date('Y-m-d');
$post = $_POST['other'];
$get = InputString::of(CurrentRequest::get()->query, 'mode');

?>
