<?php

/**
 * Makes Symfony ignore the X-HTTP-Method-Override header on every request.
 *
 * Symfony honors the header by default, so a POST could report itself as a GET and skip
 * whatever getMethod() or isMethod('POST') guards. The setting is static, and Composer
 * loads this file with the autoloader, so it applies to every entry point and module
 * before any request is built.
 *
 * Backporting: don't add this file to a release that sites update without running Composer.
 * Their generated autoloader doesn't list it, so it never loads and nothing reports that.
 * Use getRealMethod() in the CSRF checks and POST-only guards you backport instead, but not
 * in REST routing or its permission checks, which must agree on the method. If a release
 * needs the setting itself, add the call to a file its autoloader already loads, such as
 * library/sanitize.inc.php. That breaks API clients that rely on the header, and it needs
 * Symfony 7.4: rel-800 and older ship 6.4, where the call is a fatal error.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use Symfony\Component\HttpFoundation\Request;

Request::setAllowedHttpMethodOverride([]);
