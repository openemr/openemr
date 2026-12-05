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
use OpenEMR\Core\Routing\ZendModuleConfig;
use OpenEMR\Core\Routing\ZendModuleConfigLoader;
use OpenEMR\Core\Routing\ZendModuleRouteLoader;
use OpenEMR\Core\Routing\ZendModuleServiceScope;
use OpenEMR\Tests\Isolated\Core\Routing\Fixture\CanaryControllerFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

#[Group('isolated')]
#[Group('core')]
class ZendModuleApplicationIsolatedTest extends TestCase
{
    private const CANARY = \Application\Controller\IndexController::class;

    private function routeLoader(): ZendModuleRouteLoader
    {
        return new ZendModuleRouteLoader(
            dirname(__DIR__, 5) . '/interface/modules/zend_modules',
        );
    }

    /**
     * matches() only consults the route collection, which the app loads for
     * the enabled modules alone, mirroring the legacy ModulesApplication.
     *
     * @param list<string> $modules
     * @param array<value-of<ZendModuleServiceScope>, array<array-key, mixed>> $scopeConfig
     */
    private function application(array $modules = ['Application', 'Acl'], array $scopeConfig = []): ZendModuleApplication
    {
        return new ZendModuleApplication(
            new ZendModuleConfig($modules, ['modules' => $modules], [], $scopeConfig),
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

    public function testHandleDispatchesCanaryEndToEnd(): void
    {
        // Full seam path: match /application, build the controller manager from
        // the module config, dispatch the genuine canary controller
        // (IndexController::indexAction -> JsonModel([])) and return the Symfony
        // JsonResponse "[]", identical to the legacy Laminas runtime output.
        $app = $this->application(['Application'], [
            'controllers' => [
                'factories' => [self::CANARY => CanaryControllerFactory::create(...)],
            ],
        ]);

        $response = $app->handle(Request::create('/application'));

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('[]', $response->getContent());
    }

    public function testHandleDispatchesCanaryFromTheRealModuleConfig(): void
    {
        // The same request, with the controller built by Application's own
        // module.config.php factory as the config loader merges it.
        $modules = ['Application'];
        $moduleConfig = (new ZendModuleConfigLoader())->load([
            'modules' => $modules,
            'module_listener_options' => [
                'module_paths' => [dirname(__DIR__, 5) . '/interface/modules/zend_modules/module'],
            ],
        ]);
        $app = new ZendModuleApplication(
            $moduleConfig,
            $this->stubRenderer(),
            new EventDispatcher(),
            $this->routeLoader(),
        );

        $response = $app->handle(Request::create('/application'));

        $this->assertInstanceOf(JsonResponse::class, $response);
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
