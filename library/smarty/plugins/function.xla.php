<?php

/**
 * xla() version for smarty templates
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2007 Christian Navalici
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Smarty {xla} function plugin
 *
 * Type:     function<br />
 * Name:     xla<br />
 * Purpose:  translate in OpenEMR and escape for html attr - Smarty templates<br />
 *
 * Examples:
 *
 * {xla t="some words"}
 *
 * @param array $params
 * @param mixed $smarty
 */


function smarty_function_xla($params, &$smarty): void
{
    if (empty($params['t']) || !is_string($params['t'])) {
        trigger_error("xla: missing or non-string 't' parameter", E_USER_WARNING);
        return;
    }

    // @phpstan-ignore argument.type (Smarty template strings are not statically analyzable as literal-string)
    echo xla($params['t']);
}
