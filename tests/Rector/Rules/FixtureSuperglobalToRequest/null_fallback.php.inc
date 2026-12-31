<?php

require_once('../globals.php');

$bare = $_POST['name'] ?? null;
$binds = [($_POST['city'] ?? null), $_GET['mode'] ?? NULL];
$guarded = isset($_GET['id']) ? $_GET['id'] : null;
$other = $_GET['page'] ?? $default ?? null;

?>
-----
<?php

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;

require_once('../globals.php');

$bare = InputString::of(CurrentRequest::get()->request, 'name');
$binds = [(InputString::of(CurrentRequest::get()->request, 'city')), InputString::of(CurrentRequest::get()->query, 'mode')];
$guarded = InputString::of(CurrentRequest::get()->query, 'id');
$other = InputString::of(CurrentRequest::get()->query, 'page') ?? $default ?? null;

?>
