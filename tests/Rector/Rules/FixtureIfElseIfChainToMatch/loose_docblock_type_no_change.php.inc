<?php

namespace OpenEMR\Tests\Rector\Fixture;

/**
 * @param string $type
 */
function looseDocblock($type)
{
    if ($type == 'P') {
        $value = 'post';
    } elseif ($type == 'G') {
        $value = 'get';
    } else {
        $value = 'request';
    }

    return $value;
}

?>
