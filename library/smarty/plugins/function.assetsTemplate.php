<?php

/**
 * assetsTemplate() version for smarty templates
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2020 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Core\Header;

/**
 * Smarty {assetsTemplate} function plugin.
 *
 *   Basically is headerTemplate without any autoloaded assets
 *
 * Type:     function<br />
 * Name:     assetsTemplate<br />
 * Purpose:  assetsTemplate in OpenEMR - Smarty templates<br />
 *
 * @param array $params
 * @param mixed $smarty
 */
function smarty_function_assetsTemplate($params, &$smarty): string
{
    $assets = [];
    if (!empty($params['assets'])) {
        $assets = explode('|', (string) $params['assets']);
    }

    return Header::setupAssets($assets);
}
