<?php

/**
 * Router script that acts like several kinds of legacy page
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use OpenEMR\Common\Http\SecurityHeaders\LegacySecurityHeaders;
use OpenEMR\Common\Http\SecurityHeaders\SecurityHeaderPolicy;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__, 7) . '/vendor/autoload.php';

ini_set('display_errors', '0');
$page = Request::createFromGlobals()->getPathInfo();
if ($page === '/own-header') {
    // Set before the registration, as the login pages do.
    header('X-Frame-Options: DENY');
}

$headers = new LegacySecurityHeaders(SecurityHeaderPolicy::fromEnvironment(new ParameterBag()));
// Twice, as when the front controller and globals.php both register.
$headers->register();
$headers->register();

match ($page) {
    // PHP sends these headers only after its extensions have shut down.
    '/empty' => header('Cache-Control: no-store, max-age=0'),
    '/redirect' => header('Location: /echo'),
    '/response' => (new Response('ok', Response::HTTP_OK, ['X-Frame-Options' => 'DENY']))->send(),
    '/error' => throw new RuntimeException('expected by the test'),
    default => print('ok'),
};
