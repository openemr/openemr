<?php

/**
 * Child-process fixture: a php -S router script for JWTClientAuthenticationServiceJwksDownloadLimitTest.
 *
 * Serves a body one byte over JWKS_LIMIT with Content-Length at /declared,
 * 4 MiB with no Content-Length at /undeclared, and an empty key set elsewhere.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// @codeCoverageIgnoreStart
// This script runs in a child process, which coverage does not instrument.
$limit = (int) getenv('JWKS_LIMIT');
header('Content-Type: application/json');
$uri = $_SERVER['REQUEST_URI'] ?? '';
switch (is_string($uri) ? parse_url($uri, PHP_URL_PATH) : null) {
    case '/declared':
        header('Content-Length: ' . ($limit + 1));
        echo str_repeat(' ', $limit + 1);
        break;
    case '/undeclared':
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        for ($i = 0; $i < 64; $i++) {
            echo str_repeat(' ', 65536);
            flush();
        }
        break;
    default:
        echo '{"keys":[]}';
}
// @codeCoverageIgnoreEnd
