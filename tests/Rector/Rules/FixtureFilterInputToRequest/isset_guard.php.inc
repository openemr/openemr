<?php

$fname = isset($_GET['fname']) ? filter_input(INPUT_GET, 'fname', FILTER_UNSAFE_RAW) : '';
$sel = (isset($_POST['archive_sel'])) ? filter_input(INPUT_POST, 'archive_sel') : '';
$summary = isset($_GET['summary']) ? filter_input(INPUT_GET, 'summary', FILTER_UNSAFE_RAW) : false;

?>
-----
<?php

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;

$fname = InputString::of(CurrentRequest::get()->query, 'fname') ?? '';
$sel = InputString::of(CurrentRequest::get()->request, 'archive_sel') ?? '';
$summary = InputString::of(CurrentRequest::get()->query, 'summary') ?? false;

?>
