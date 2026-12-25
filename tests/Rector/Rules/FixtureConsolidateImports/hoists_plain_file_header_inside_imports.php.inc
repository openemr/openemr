<?php

use Vendor\Alpha;
/*
 * Form handler.
 *
 * @package Demo
 */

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

echo Alpha::run() . Beta::run();

?>
