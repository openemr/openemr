<?php

/**
 * Makes Symfony ignore the X-HTTP-Method-Override header on every request.
 *
 * Symfony honors the header by default, so a POST could report itself as a GET and skip
 * whatever getMethod() or isMethod('POST') guards. The setting is static, and Composer
 * loads this file with the autoloader, so it applies to every entry point and module
 * before any request is built.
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
