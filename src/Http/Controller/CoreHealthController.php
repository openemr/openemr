<?php

/**
 * Front-controller canary for the primary router.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 Sherwin Gaddis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Http\Controller;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /_oe/_core/health — proves modern routing without touching the database.
 */
final class CoreHealthController
{
    /**
     * @param array<string, mixed> $parameters
     */
    public function __invoke(ServerRequestInterface $request, array $parameters = []): ResponseInterface
    {
        $payload = [
            'ok' => true,
            'service' => 'openemr-primary-router',
            'plugin' => $parameters['_plugin'] ?? null,
            'path' => $request->getUri()->getPath(),
        ];

        return new Response(
            200,
            ['Content-Type' => 'application/json'],
            json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }
}
