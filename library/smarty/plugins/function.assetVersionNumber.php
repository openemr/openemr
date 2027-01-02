<?php

/**
 * assetVersionNumber() version for smarty templates
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2007 Christian Navalici
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Core\OEGlobalsBag;

/**
 * Smarty {assetVersionNumber} function plugin.
 *
 * Type:     function<br />
 * Name:     assetVersionNumber<br />
 * Purpose:  Return the version number to be used in a script or style asset include ie script?v={assetVersionNumber}<br />
 *
 * Examples:
 *
 * {assetVersionNumber}
 *
 * @param array $params
 * @param mixed $smarty
 */
function smarty_function_assetVersionNumber($params, &$smarty): string
{
    // version.php sets v_js_includes to an int for a release and to an md5
    // string in dev. interface/globals.php publishes it through VersionFile,
    // whose $jsIncludes is int|string and which throws rather than yielding
    // null, so a bootstrapped request always has a usable value here.
    //
    // Narrow the raw value anyway: Smarty templates can render before
    // globals.php has run, and an absent key reads back as null.
    $configured = OEGlobalsBag::getInstance()->get('v_js_includes');

    // Any unusable value falls back to the current timestamp. A constant
    // fallback would be cached by the browser indefinitely, so a stale asset
    // would survive until a usable version came back AND its value changed. A
    // per-request value guarantees a cache miss instead, which is the safe way
    // for a cache buster to fail.
    $version = match (true) {
        is_string($configured) && $configured !== '' => $configured,
        is_int($configured) => (string) $configured,
        default => (string) time(),
    };

    return attr_url($version);
}
