<?php

require_once('../globals.php');

$bare = $_POST['name'];
$fallback = $_GET['mode'] ?? 'view';
$cookie = $_COOKIE['theme'];
$cast = (int) $_POST['id'];
$short = $_GET['page'] ?: 1;
$nested = strtoupper(trim((string) $_GET['code']));
if ($_POST['action'] === 'save' && isset($_POST['form'])) {
    echo text($_POST['note']);
}
if (!empty($_POST['save']) || empty($_GET['draft'])) {
    exit;
}
$closure = fn () => $_GET['sort'];

?>
-----
<?php

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;

require_once('../globals.php');

$bare = InputString::of(CurrentRequest::get()->request, 'name');
$fallback = InputString::of(CurrentRequest::get()->query, 'mode') ?? 'view';
$cookie = InputString::of(CurrentRequest::get()->cookies, 'theme');
$cast = (int) InputString::of(CurrentRequest::get()->request, 'id');
$short = InputString::of(CurrentRequest::get()->query, 'page') ?: 1;
$nested = strtoupper(trim((string) InputString::of(CurrentRequest::get()->query, 'code')));
if (InputString::of(CurrentRequest::get()->request, 'action') === 'save' && CurrentRequest::get()->request->has('form')) {
    echo text(InputString::of(CurrentRequest::get()->request, 'note'));
}
if (!InputString::isBlank(CurrentRequest::get()->request, 'save') || InputString::isBlank(CurrentRequest::get()->query, 'draft')) {
    exit;
}
$closure = fn () => InputString::of(CurrentRequest::get()->query, 'sort');

?>
