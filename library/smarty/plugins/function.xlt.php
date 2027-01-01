<?php

/**
 * xlt() version for smarty templates
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2007 Christian Navalici
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


/**
 * Smarty {xlt} function plugin
 *
 * Type:     function<br />
 * Name:     xlt<br />
 * Purpose:  translate in OpenEMR - Smarty templates<br />
 *
 * Examples:
 *
 * {xlt t="some words"}
 *
 * @param array $params
 * @param mixed $smarty
 */


function smarty_function_xlt($params, &$smarty): void
{
    if (empty($params['t']) || !is_string($params['t'])) {
        trigger_error("xlt: missing or non-string 't' parameter", E_USER_WARNING);
        return;
    }

    // @phpstan-ignore argument.type (Smarty template strings are not statically analyzable as literal-string)
    echo xlt($params['t']);
}
