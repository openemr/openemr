<?php

/**
 * Authentication gate for primary-router plugin routes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 Sherwin Gaddis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Http\Middleware;

use GuzzleHttp\Psr7\Response;
use OpenEMR\Plugin\PluginAuth;
use OpenEMR\Plugin\RouteDefinition;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Milestone-3 skeleton:
 * - `_auth=none` is allowed (health canaries only).
 * - `_auth=session` and `_auth=oauth` return 401 until full session/OAuth
 *   bridges are wired into the front controller (no silent bypass).
 *
 * CSRF and ACL hooks are expressed on the route defaults and enforced here
 * only as "not yet implemented" barriers so callers cannot assume security.
 */
final class PluginAuthMiddleware
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $routeParameters
     * @return ResponseInterface|null Null when the request may proceed
     */
    public function authorize(ServerRequestInterface $request, array $routeParameters): ?ResponseInterface
    {
        $authValue = $routeParameters[RouteDefinition::ATTR_AUTH] ?? PluginAuth::Session->value;
        try {
            $auth = PluginAuth::from((string) $authValue);
        } catch (\ValueError) {
            $this->logger->warning('Unknown route auth mode', ['auth' => $authValue]);
            return $this->deny(401, 'invalid_auth_mode');
        }

        return match ($auth) {
            PluginAuth::None => null,
            PluginAuth::Session => $this->deny(
                401,
                'session_auth_not_configured',
                'Primary-router session authentication is not fully wired yet. Use legacy module entry or wait for middleware completion.'
            ),
            PluginAuth::Oauth => $this->deny(
                401,
                'oauth_auth_not_configured',
                'Primary-router OAuth authentication is not fully wired yet. Prefer /apis routes or complete middleware.'
            ),
        };
    }

    private function deny(int $status, string $code, string $message = ''): ResponseInterface
    {
        $payload = [
            'error' => $code,
            'message' => $message !== '' ? $message : $code,
        ];
        return new Response(
            $status,
            ['Content-Type' => 'application/json'],
            json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }
}
