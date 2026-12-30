<?php

/**
 * Modern primary router: match plugin/core routes before FallbackRouter.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sherwin Gaddis <sherwingaddis@gmail.com>
 * @copyright Copyright (c) 2026 Sherwin Gaddis
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Http;

use OpenEMR\Http\Middleware\PluginAuthMiddleware;
use OpenEMR\Plugin\PluginRegistry;
use OpenEMR\Plugin\RouteDefinition;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * Attempts to dispatch a request against the merged core + plugin route table.
 * Returns null when no modern route matches so the front controller can fall
 * through to {@see \OpenEMR\BC\FallbackRouter}.
 */
final class PrimaryRouter
{
    private ?RouteCollection $routes = null;

    /**
     * @param \Closure(class-string): object $controllerResolver
     *        Closed over the PSR-11 container at wiring time; never exposed as
     *        a public service locator API. Typed as Closure because PHP disallows
     *        `callable` as a property type.
     */
    public function __construct(
        private readonly PluginRegistry $pluginRegistry,
        private readonly PluginAuthMiddleware $authMiddleware,
        private readonly LoggerInterface $logger,
        private readonly \Closure $controllerResolver,
    ) {
    }

    /**
     * @return ResponseInterface|null Null means "not handled — use fallback"
     */
    public function match(ServerRequestInterface $request): ?ResponseInterface
    {
        $path = $request->getUri()->getPath();
        // Strip trailing slash except for root so /_oe/x/ and /_oe/x both work.
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }

        $context = new RequestContext();
        $context->setMethod(strtoupper($request->getMethod()));
        $context->setPathInfo($path);

        $matcher = new UrlMatcher($this->routeCollection(), $context);

        try {
            $parameters = $matcher->match($path);
        } catch (ResourceNotFoundException) {
            return null;
        } catch (MethodNotAllowedException $e) {
            $this->logger->notice('Primary router method not allowed', [
                'path' => $path,
                'method' => $request->getMethod(),
                'allowed' => $e->getAllowedMethods(),
            ]);
            return $this->jsonResponse(405, [
                'error' => 'method_not_allowed',
                'allowed' => $e->getAllowedMethods(),
            ]);
        }

        $authGate = $this->authMiddleware->authorize($request, $parameters);
        if ($authGate !== null) {
            return $authGate;
        }

        $controllerId = $parameters[RouteDefinition::ATTR_CONTROLLER] ?? null;
        if (!is_string($controllerId) || $controllerId === '') {
            $this->logger->error('Matched route missing controller', ['parameters' => $parameters]);
            return $this->jsonResponse(500, ['error' => 'route_misconfigured']);
        }

        try {
            $resolver = $this->controllerResolver;
            $controller = $resolver($controllerId);
        } catch (Throwable $e) {
            $this->logger->error('Controller resolve failed', [
                'controller' => $controllerId,
                'exception' => $e,
            ]);
            return $this->jsonResponse(500, ['error' => 'controller_unavailable']);
        }

        try {
            if (is_callable($controller)) {
                $result = $controller($request, $parameters);
            } elseif (method_exists($controller, 'handle')) {
                $result = $controller->handle($request, $parameters);
            } else {
                $this->logger->error('Controller is not invokable and has no handle()', [
                    'controller' => $controller::class,
                ]);
                return $this->jsonResponse(500, ['error' => 'controller_not_invokable']);
            }
        } catch (Throwable $e) {
            $this->logger->error('Controller threw', [
                'controller' => $controllerId,
                'exception' => $e,
            ]);
            return $this->jsonResponse(500, ['error' => 'controller_error']);
        }

        if ($result instanceof ResponseInterface) {
            return $result;
        }

        $this->logger->error('Controller returned non-Response', [
            'controller' => $controllerId,
            'type' => get_debug_type($result),
        ]);
        return $this->jsonResponse(500, ['error' => 'invalid_controller_result']);
    }

    private function routeCollection(): RouteCollection
    {
        return $this->routes ??= $this->pluginRegistry->routeCollection();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonResponse(int $status, array $payload): ResponseInterface
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        // Prefer PSR-17 if the resolver path supplied factories later; keep
        // self-contained for the MVP to avoid circular wiring.
        return new \GuzzleHttp\Psr7\Response(
            $status,
            ['Content-Type' => 'application/json'],
            $body
        );
    }
}
