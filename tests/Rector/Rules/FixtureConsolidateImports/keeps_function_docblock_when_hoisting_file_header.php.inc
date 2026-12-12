<?php

use Vendor\Alpha;

/**
 * Escaping functions.
 *
 * @package Demo
 */

/**
 * Escape a value.
 */
function escape(string $value): string
{
    return Alpha::escape($value);
}

?>
-----
<?php

/**
 * Escaping functions.
 *
 * @package Demo
 */
use Vendor\Alpha;

/**
 * Escape a value.
 */
function escape(string $value): string
{
    return Alpha::escape($value);
}

?>
