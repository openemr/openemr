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

use Laminas\ServiceManager\ServiceManager;
use OpenEMR\Core\Routing\ServiceManagerControllerLocator;
use OpenEMR\Core\Routing\ZendControllerManager;
use OpenEMR\Tests\Isolated\Core\Routing\Fixture\CanaryControllerFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
#[Group('core')]
final class ServiceManagerControllerLocatorIsolatedTest extends TestCase
{
    private const CANARY = \Application\Controller\IndexController::class;

    /**
     * The seam's controller manager with the canary registered through its
     * real factory.
     */
    private function controllerManager(): ZendControllerManager
    {
        return new ZendControllerManager(new ServiceManager(), [
            'factories' => [
                self::CANARY => CanaryControllerFactory::create(...),
            ],
        ]);
    }

    public function testHasReflectsControllerManager(): void
    {
        $locator = new ServiceManagerControllerLocator($this->controllerManager());

        $this->assertTrue($locator->has(self::CANARY));
        $this->assertFalse($locator->has('Nonexistent\\Controller'));
    }

    public function testGetReturnsAbstractActionController(): void
    {
        $locator = new ServiceManagerControllerLocator($this->controllerManager());

        $controller = $locator->get(self::CANARY);

        $this->assertInstanceOf(\Application\Controller\IndexController::class, $controller);
    }

    public function testGetUnknownControllerThrows(): void
    {
        $locator = new ServiceManagerControllerLocator($this->controllerManager());

        $this->expectException(\RuntimeException::class);
        $locator->get('Nonexistent\\Controller');
    }

    public function testGetNonActionControllerThrows(): void
    {
        // The controller manager accepts any object, so a plain object resolves
        // but is not an AbstractActionController; the locator must reject it
        // rather than hand it to the resolver.
        $controllerManager = $this->controllerManager();
        $controllerManager->setService('Plain\\Object', new \stdClass());

        $locator = new ServiceManagerControllerLocator($controllerManager);

        $this->expectException(\RuntimeException::class);
        $locator->get('Plain\\Object');
    }
}
