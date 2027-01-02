<?php

require_once('../globals.php');

$same = isset($_GET['id']) ? $_GET['id'] : 'none';
$trimmed = isset($_POST['name']) ? trim((string) $_POST['name']) : '';
$otherElse = isset($_GET['date']) ? trim((string) $_GET['date']) : date('Y-m-d');
$otherKey = isset($_GET['a']) ? $_GET['b'] : '';

?>
-----
<?php

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;

require_once('../globals.php');

$same = InputString::of(CurrentRequest::get()->query, 'id') ?? 'none';
$trimmed = trim(InputString::of(CurrentRequest::get()->request, 'name') ?? '');
$otherElse = CurrentRequest::get()->query->has('date') ? trim((string) InputString::of(CurrentRequest::get()->query, 'date')) : date('Y-m-d');
$otherKey = CurrentRequest::get()->query->has('a') ? InputString::of(CurrentRequest::get()->query, 'b') : '';

?>
