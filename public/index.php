<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use Firehed\Container\TypedContainerInterface;
use GuzzleHttp\Psr7\ServerRequest;
use OpenEMR\BC\Deprecation;
use OpenEMR\BC\FallbackRouter;
use OpenEMR\Common\Http\SecurityHeaders\LegacySecurityHeaders;
use OpenEMR\Common\Http\SecurityHeaders\SecurityHeaderPolicy;
use OpenEMR\Core\OEEnvBag;
use OpenEMR\Http\PrimaryRouter;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

$container = require_once __DIR__ . '/../bootstrap.php';
if (!$container instanceof TypedContainerInterface) {
    throw new \LogicException('bootstrap.php must return a ' . TypedContainerInterface::class);
}

Deprecation::configureMode($_ENV['OPENEMR_DEPRECATION_MODE'] ?? getenv('OPENEMR_DEPRECATION_MODE'));

$request = ServerRequest::fromGlobals();

// Guard against non-web requests, e.g. PHP_SAPI === 'cli'?

const FRONT_CONTROLLER_USED = true;

// Register before routing, so error responses get the headers too.
(new LegacySecurityHeaders(SecurityHeaderPolicy::fromEnvironment(OEEnvBag::getInstance())))->register();

$logger = $container->get(LoggerInterface::class);
$logger->debug('Request routed through front-controller');

// Primary router: modern DI controllers (core canaries + enabled contribution packages).
// Unmatched requests fall through to FallbackRouter / legacy scripts.
// See docs/architecture/contribution-packages.md and RFC #16976.
$primaryRouter = $container->get(PrimaryRouter::class);
$modernResponse = $primaryRouter->match($request);
if ($modernResponse instanceof ResponseInterface) {
    $logger->debug('Request handled by primary router');
    http_response_code($modernResponse->getStatusCode());
    foreach ($modernResponse->getHeaders() as $name => $values) {
        foreach ($values as $value) {
            header($name . ': ' . $value, false);
        }
    }
    echo (string) $modernResponse->getBody();
    return;
}

$router = $container->get(FallbackRouter::class);
$fileToInclude = $router->performLegacyRouting($request);
if ($fileToInclude === null) {
    // PHP shouldn't handle static assets, etc. Returning false allows the
    // built-in webserver (`php -S`) to handle it. With a properly-configured
    // normal server, this won't be reached.
    return false;
}

$logger->debug('Routed to {file}', ['file' => $fileToInclude]);

/*
 * At some point in the future, the front-controller will be require. Adding
 * code like the following into a central-but-legacy point (e.g.
 * interface/globals.php) can aid in verifying correct routing.
 *
register_shutdown_function(function ()  use ($logger) {
    if (!defined('FRONT_CONTROLLER_USED')) {
        $logger->warning(
            'The request to {req_url} did not go through the front controller. This ' .
            'means your web server may not be configured correctly. See ' .
            '{doc_url} for more details.',
            [
                'req_url' => $_SERVER['REQUEST_URI'] ?? '(unknown)',
                'doc_url' => 'https://need-some-page',
            ],
        );
    }
});
 */

// Finally, delegate the request to the original legacy path.
//
// For global variables to get the correct scoping, this needs to be done at
// the file root level instead of inside a function. GLOBALS and OEGlobalsBag
// are fine, but the raw variables don't get defined when called from a function
//
// But at minimum, clean up the vars from _this_ file.
unset($container, $request, $logger, $router, $primaryRouter, $modernResponse);
// Turn off strict-mode error handler for fallback code (see bootstrap addition
// and #11411)
restore_error_handler();

require $fileToInclude;
