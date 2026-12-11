<?php

/**
 * Child-process fixture: a php -S router script for JWTClientAuthenticationServiceJwksDownloadLimitTest.
 *
 * Serves a body one byte over JWKS_LIMIT with Content-Length at /declared,
 * 4 MiB with no Content-Length at /undeclared, a gzip body that decodes to
 * 4 MiB at /gzip-expands, a gzipped empty key set at /gzip, exactly JWKS_LIMIT
 * bytes at /at-limit, a body sent one byte a second at /slow, and an empty
 * key set elsewhere.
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
    case '/at-limit':
        echo str_repeat(' ', $limit);
        break;
    case '/gzip-expands':
        header('Content-Encoding: gzip');
        echo gzencode(str_repeat(' ', 64 * 65536));
        break;
    case '/gzip':
        header('Content-Encoding: gzip');
        echo gzencode('{"keys":[]}');
        break;
    case '/slow':
        // Send one byte a second. PHP ends the script at the first write
        // after the client disconnects, which frees this single-worker
        // server for the next test; the cap stops it if the client never does.
        header('Content-Length: 1000');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        echo '{"keys":[';
        flush();
        for ($i = 0; $i < 30; $i++) {
            sleep(1);
            echo ' ';
            flush();
        }
        break;
    default:
        echo '{"keys":[]}';
}
// @codeCoverageIgnoreEnd
