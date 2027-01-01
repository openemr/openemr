<?php

if (isset($_GET['portal'])) {
    require_once(__DIR__ . '/../vendor/autoload.php');
    $early = $_GET['portal'];
}

require_once(__DIR__ . '/../interface/globals.php');

$late = $_GET['late'];

?>
-----
<?php

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;

if (isset($_GET['portal'])) {
    require_once(__DIR__ . '/../vendor/autoload.php');
    $early = $_GET['portal'];
}

require_once(__DIR__ . '/../interface/globals.php');

$late = InputString::of(CurrentRequest::get()->query, 'late');

?>
