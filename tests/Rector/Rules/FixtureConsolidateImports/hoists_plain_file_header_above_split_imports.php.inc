<?php

use Vendor\Alpha;

/*
 * Form handler.
 *
 * @package Demo
 */

require_once __DIR__ . '/globals.php';

use Vendor\Beta;

echo Alpha::run() . Beta::run();

?>
-----
<?php

/*
 * Form handler.
 *
 * @package Demo
 */
use Vendor\Alpha;
use Vendor\Beta;
require_once __DIR__ . '/globals.php';

echo Alpha::run() . Beta::run();

?>
