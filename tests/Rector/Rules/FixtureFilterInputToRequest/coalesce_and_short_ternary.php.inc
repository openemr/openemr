<?php

$mode = filter_input(INPUT_GET, 'mode') ?? 'view';
$name = filter_input(INPUT_POST, 'name', FILTER_UNSAFE_RAW) ?: '';
$theme = filter_input(INPUT_COOKIE, 'theme', FILTER_DEFAULT, FILTER_REQUIRE_SCALAR) ?? $fallback;
$upper = FILTER_INPUT(INPUT_GET, 'upper') ?? '';

?>
-----
<?php

use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;

$mode = InputString::of(CurrentRequest::get()->query, 'mode') ?? 'view';
$name = InputString::of(CurrentRequest::get()->request, 'name') ?: '';
$theme = InputString::of(CurrentRequest::get()->cookies, 'theme') ?? $fallback;
$upper = InputString::of(CurrentRequest::get()->query, 'upper') ?? '';

?>
