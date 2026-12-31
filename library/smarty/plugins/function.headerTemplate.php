<?php

/**
 * headerTemplate() version for smarty templates
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2017 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Core\Header;

/**
 * Smarty {headerTemplate} function plugin.
 *
 * Type:     function<br />
 * Name:     headerTemplate<br />
 * Purpose:  headerTemplate in OpenEMR - Smarty templates<br />
 *
 * @param array $params
 * @param mixed $smarty
 */
function smarty_function_headerTemplate($params, &$smarty): string
{
    $assets = [];
    if (!empty($params['assets'])) {
        $assets = explode('|', (string) $params['assets']);
    }

    // Pass $echoOutput = false so setupHeader() only returns the markup. As a Smarty
    // function plugin, the value returned here is printed at the {headerTemplate} tag.
    // With the default $echoOutput = true, setupHeader() would also echo the markup,
    // emitting the entire header (jQuery, Bootstrap, etc.) twice from a single tag --
    // double-binding Bootstrap's data-api handlers (e.g. dropdowns open then instantly
    // close). See OpenEMR\Core\Header::setupHeader().
    return Header::setupHeader($assets, false);
}
