<?php

/**
 * Routes requests to the layout statement controllers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\LBF;

use Composer\Pcre\Preg;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\LBF\Controller\AdminController;
use OpenEMR\Services\LBF\Controller\GenerateController;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class StatementEntry
{
    private static function routes(): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add('generate', new Route('/app/lbf-statements/generate'));
        $routes->add('admin', new Route('/app/lbf-statements/rules'));
        $routes->add('open', new Route('/app/lbf-statements/open'));

        return $routes;
    }

    public static function path(string $page): string
    {
        $routes = self::routes();
        if ($routes->get($page) === null) {
            throw new \InvalidArgumentException('Unknown layout statement page.');
        }

        return (new UrlGenerator($routes, new RequestContext()))->generate($page);
    }

    /**
     * Path within OpenEMR for an Apache or nginx rewrite, the front controller,
     * or nginx sending an unknown path to the root index.
     */
    public static function requestPath(Request $request, string $webRoot): ?string
    {
        $uri = $request->server->getString('REQUEST_URI');
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }
        // An nginx rewrite that kept the slash after app gave /app//index.php.
        $path = Preg::replace('#/{2,}#', '/', $path);
        $webRoot = rtrim($webRoot, '/');
        if ($webRoot !== '') {
            if (!str_starts_with($path, $webRoot . '/')) {
                return null;
            }
            $path = substr($path, strlen($webRoot));
        }
        if ($path === '/app' || $path === '/app/index.php') {
            return '/app';
        }
        if (str_starts_with($path, '/app/index.php/')) {
            return '/app/' . substr($path, strlen('/app/index.php/'));
        }

        return str_starts_with($path, '/app/') ? $path : null;
    }

    public static function match(Request $request, string $webRoot): ?string
    {
        $path = self::requestPath($request, $webRoot);
        if ($path === null) {
            return null;
        }
        try {
            // The controllers decide how each HTTP method is handled.
            $matched = (new UrlMatcher(self::routes(), new RequestContext()))->match($path);
        } catch (ResourceNotFoundException) {
            return null;
        }
        $name = $matched['_route'] ?? null;

        return is_string($name) ? $name : null;
    }

    /**
     * Recognize a routed page before loading globals, when nginx sends it to
     * the root index. The installation may be in a subdirectory.
     */
    public static function isRootFallback(Request $request, string $projectDir): bool
    {
        $path = parse_url($request->server->getString('REQUEST_URI'), PHP_URL_PATH);
        $documentRoot = $request->server->getString('DOCUMENT_ROOT');
        if (!is_string($path)) {
            return false;
        }
        $project = realpath($projectDir);
        $document = realpath($documentRoot);
        if ($project === false || $document === false) {
            return false;
        }
        $document = rtrim($document, '/');
        if ($project === $document || str_starts_with($project, $document . '/')) {
            return self::requestPath($request, substr($project, strlen($document))) !== null;
        }
        if (self::requestPath($request, '') !== null) {
            return true;
        }

        return self::requestPath($request, self::relativeWebRoot($project, $document)) !== null;
    }

    /**
     * The web root, found on directory boundaries so a sibling Alias install
     * such as /var/www/html-openemr beside /var/www/html gives /html-openemr.
     */
    public static function webRoot(Request $request, string $projectDir): string
    {
        $project = realpath($projectDir);
        $project = $project === false ? $projectDir : $project;
        $document = realpath($request->server->getString('DOCUMENT_ROOT'));
        $document = $document === false ? '' : $document;
        if (DIRECTORY_SEPARATOR === '\\') {
            $document = str_replace('\\', '/', $document);
            $project = str_replace('\\', '/', $project);
        }

        return self::relativeWebRoot(rtrim($project, '/'), rtrim($document, '/'));
    }

    private static function relativeWebRoot(string $project, string $document): string
    {
        if ($document === '') {
            return '';
        }
        if ($project === $document) {
            return '';
        }
        if (str_starts_with($project, $document . '/')) {
            return substr($project, strlen($document));
        }
        // An Alias install outside the document root, such as /var/www/openemr served
        // as /openemr beside /var/www/html. The web root is what follows the parent
        // directories the two paths share, so a sibling such as /var/www/html-openemr
        // gives /html-openemr and never part of a directory name.
        $projectParts = explode('/', trim($project, '/'));
        $documentParts = explode('/', trim($document, '/'));
        $shared = 0;
        while (
            $shared < count($projectParts) - 1
            && $shared < count($documentParts)
            && $projectParts[$shared] === $documentParts[$shared]
        ) {
            $shared++;
        }

        return '/' . implode('/', array_slice($projectParts, $shared));
    }

    /**
     * nginx's generic fallback sends an unknown path to /index.php without
     * its query string. The original request URI still contains it.
     */
    public static function restoreRootFallbackQuery(Request $request): void
    {
        if ($request->server->getString('QUERY_STRING') !== '' || $request->query->count() !== 0) {
            return;
        }
        $query = parse_url($request->server->getString('REQUEST_URI'), PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return;
        }
        $parameters = [];
        parse_str($query, $parameters);
        $restored = [];
        foreach ($parameters as $key => $value) {
            $restored[(string) $key] = $value;
        }
        $request->query = new InputBag($restored);
        $request->server->set('QUERY_STRING', $query);
        // globals.php still reads the site from $_GET.
        // @phpstan-ignore openemr.forbiddenRequestGlobals
        $_GET = $parameters;
    }

    public static function dispatch(Request $request, string $webRoot, bool $patientPortalSession): void
    {
        if ($patientPortalSession) {
            (new Response(xlt('Access Denied'), Response::HTTP_FORBIDDEN))->send();
            return;
        }
        $page = self::match($request, $webRoot);
        if ($page === null) {
            (new Response(xlt('That page was not found.'), Response::HTTP_NOT_FOUND))->send();
            return;
        }
        $kernel = OEGlobalsBag::getInstance()->getKernel();
        $bootstrap = Bootstrap::instantiate($kernel->getEventDispatcher(), $kernel);
        $controllerRequest = $request;
        match ($page) {
            'generate' => (new GenerateController($bootstrap))->run($controllerRequest),
            'admin' => (new AdminController($bootstrap))->run($controllerRequest),
            'open' => (new OpenForm())->run($controllerRequest),
            default => (new Response(xlt('That page was not found.'), Response::HTTP_NOT_FOUND))->send(),
        };
    }
}
