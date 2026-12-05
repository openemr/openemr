<?php

/**
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core\Routing;

use Laminas\View\Renderer\RendererInterface;
use Laminas\View\Resolver\ResolverInterface;
use OpenEMR\Core\Routing\ZendModuleApplication;
use OpenEMR\Core\Routing\ZendModuleConfigLoader;
use OpenEMR\Core\Routing\ZendModuleContainerFactory;
use OpenEMR\Core\Routing\ZendModuleRouteLoader;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
#[Group('core')]
class ZendModuleApplicationIsolatedTest extends TestCase
{
    private function routeLoader(): ZendModuleRouteLoader
    {
        return new ZendModuleRouteLoader(
            dirname(__DIR__, 5) . '/interface/modules/zend_modules',
        );
    }

    /**
     * @param list<string> $modules
     */
    private function application(array $modules = ['Application', 'Acl']): ZendModuleApplication
    {
        return new ZendModuleApplication(
            [
                'modules' => $modules,
                'module_listener_options' => [
                    'module_paths' => [dirname(__DIR__, 5) . '/interface/modules/zend_modules/module'],
                ],
            ],
            new ZendModuleConfigLoader(),
            new ZendModuleContainerFactory(),
            $this->stubRenderer(),
            new EventDispatcher(),
            $this->routeLoader(),
        );
    }

    public function testMatchesCanaryRoute(): void
    {
        // The canary (/application) is on the allowlist and resolves to a route.
        $this->assertTrue($this->application()->matches('/application'));
    }

    public function testDoesNotMatchNonCanaryModuleRoute(): void
    {
        // /acl resolves to a real route but is intentionally NOT on the canary
        // allowlist: its controller needs the Laminas MVC context the resolver
        // shim does not set up, so it must stay on the legacy runtime.
        $app = $this->application();
        $this->assertFalse($app->matches('/acl'));
        $this->assertFalse($app->matches('/acl/edit/7'));
    }

    public function testDoesNotMatchUnknownRoute(): void
    {
        $app = $this->application();
        $this->assertFalse($app->matches('/no-such-module-route'));
        $this->assertFalse($app->matches('/acl/edit/not-a-number'));
    }

    public function testCanaryPathOnAllowlistButUnroutedDoesNotMatch(): void
    {
        // /application is on the canary allowlist, but with Application absent
        // from the enabled modules its route is never loaded, so match() throws
        // and matches() returns false via the catch.
        $this->assertFalse($this->application(['Acl'])->matches('/application'));
    }

    public function testMatchingLoadsNoModuleConfig(): void
    {
        // Loading this config would throw on the unresolvable module, so
        // building the app and matching must not load it.
        $this->assertTrue($this->application(['Application', 'NoSuchModule'])->matches('/application'));
    }

    public function testHandleThrowsWhenModuleConfigDoesNotLoad(): void
    {
        // The front controller falls back to the legacy runtime on this throw.
        $app = $this->application(['Application', 'NoSuchModule']);

        $this->expectException(\UnexpectedValueException::class);
        $app->handle(Request::create('/application'));
    }

    public function testHandleDispatchesCanaryEndToEnd(): void
    {
        // Full seam path: match /application, load Application's module config,
        // build the controller with its own factory, dispatch the canary
        // (IndexController::indexAction -> JsonModel([])) and return the Symfony
        // JsonResponse "[]", identical to the legacy Laminas runtime output.
        $response = $this->application(['Application'])->handle(Request::create('/application'));

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('[]', $response->getContent());
    }

    private function stubRenderer(): RendererInterface
    {
        return new class implements RendererInterface {
            public function getEngine(): self
            {
                return $this;
            }

            public function setResolver(ResolverInterface $resolver): self
            {
                return $this;
            }

            /**
             * @param mixed $values
             */
            public function render($nameOrModel, $values = null): string
            {
                return '<unused/>';
            }
        };
    }
}
