<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core\Routing;

use Laminas\ServiceManager\Exception\InvalidServiceException;
use Laminas\ServiceManager\Exception\ServiceNotFoundException;
use Laminas\ServiceManager\Factory\AbstractFactoryInterface;
use OpenEMR\Core\Routing\ZendModuleConfig;
use OpenEMR\Core\Routing\ZendModuleContainerFactory;
use OpenEMR\Core\Routing\ZendModuleServices;
use OpenEMR\Core\Routing\ZendModuleServiceScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[Group('isolated')]
#[Group('core')]
final class ZendModuleContainerFactoryIsolatedTest extends TestCase
{
    /**
     * @param array<value-of<ZendModuleServiceScope>, array<array-key, mixed>> $scopeConfig
     */
    private function services(array $scopeConfig, ?EventDispatcherInterface $dispatcher = null): ZendModuleServices
    {
        $moduleConfig = new ZendModuleConfig(
            ['Fixture'],
            ['modules' => ['Fixture']],
            ['merged' => true],
            $scopeConfig,
        );

        return (new ZendModuleContainerFactory())->create($moduleConfig, $dispatcher ?? new EventDispatcher());
    }

    public function testRegistersTheServicesLaminasMvcWouldHaveSet(): void
    {
        $dispatcher = new EventDispatcher();
        $services = $this->services([], $dispatcher)->services;

        $this->assertSame(['merged' => true], $services->get('config'));
        $this->assertSame(['merged' => true], $services->get('Config'));
        $this->assertSame(['modules' => ['Fixture']], $services->get('ApplicationConfig'));
        $this->assertSame($dispatcher, $services->get(EventDispatcherInterface::class));
    }

    public function testAppliesTheServiceManagerScope(): void
    {
        $service = new \stdClass();
        $services = $this->services([
            'service_manager' => ['services' => ['fixture.service' => $service]],
        ])->services;

        $this->assertSame($service, $services->get('fixture.service'));
    }

    public function testControllerFactoriesReceiveTheParentContainer(): void
    {
        $received = null;
        $services = $this->services([
            'controllers' => [
                'factories' => [
                    'Fixture\\Controller' => static function (ContainerInterface $container) use (&$received): object {
                        $received = $container;
                        return new \stdClass();
                    },
                ],
            ],
        ]);

        $controller = $services->controllers->get('Fixture\\Controller');

        $this->assertInstanceOf(\stdClass::class, $controller);
        $this->assertSame($services->services, $received);
        $this->assertSame(
            $services->controllers,
            $services->services->get(ZendModuleContainerFactory::CONTROLLER_MANAGER),
        );
    }

    public function testControllerManagerDoesNotInstantiateUnconfiguredClasses(): void
    {
        $services = $this->services([]);

        $this->assertFalse($services->controllers->has(\stdClass::class));
        $this->expectException(ServiceNotFoundException::class);
        $services->controllers->get(\stdClass::class);
    }

    public function testControllerManagerRejectsNonObjects(): void
    {
        $services = $this->services([
            'controllers' => [
                'factories' => ['Fixture\\NotAnObject' => static fn(): string => 'controller'],
            ],
        ]);

        $this->expectException(InvalidServiceException::class);
        $services->controllers->get('Fixture\\NotAnObject');
    }

    public function testNarrowsEverySupportedServiceKey(): void
    {
        $abstractFactory = new class implements AbstractFactoryInterface {
            public function canCreate(ContainerInterface $container, $requestedName): bool
            {
                return $requestedName === 'fixture.abstract';
            }

            /**
             * @param array<mixed>|null $options
             * @return \ArrayObject<string, bool>
             */
            public function __invoke(ContainerInterface $container, $requestedName, ?array $options = null): \ArrayObject
            {
                return new \ArrayObject(['abstract' => true]);
            }
        };
        $services = $this->services([
            'service_manager' => [
                'abstract_factories' => [$abstractFactory],
                'aliases' => ['fixture.alias' => \ArrayObject::class],
                'invokables' => [\ArrayObject::class => \ArrayObject::class],
                'services' => ['fixture.array' => ['configured' => true]],
                'shared' => [\ArrayObject::class => false],
                'shared_by_default' => true,
            ],
        ])->services;

        $this->assertNotSame($services->get('fixture.alias'), $services->get('fixture.alias'));
        $this->assertSame(['configured' => true], $services->get('fixture.array'));
        $this->assertEquals(new \ArrayObject(['abstract' => true]), $services->get('fixture.abstract'));
    }

    /**
     * @param array<array-key, mixed> $serviceConfig
     */
    #[DataProvider('malformedServiceConfigProvider')]
    public function testRejectsMalformedServiceConfig(array $serviceConfig): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->services(['service_manager' => $serviceConfig]);
    }

    /**
     * @return array<string, array{array<array-key, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function malformedServiceConfigProvider(): array
    {
        return [
            'unsupported delegators' => [['delegators' => []]],
            'unsupported initializers' => [['initializers' => []]],
            'unsupported lazy_services' => [['lazy_services' => []]],
            'factories not an array' => [['factories' => 'nope']],
            'aliases not a string map' => [['aliases' => ['alias' => 1]]],
            'invokables with an integer key' => [['invokables' => ['Fixture']]],
            'abstract factory not an abstract factory' => [['abstract_factories' => [\stdClass::class]]],
            'service not an object or array' => [['services' => ['fixture' => 'scalar']]],
            'service without a name' => [['services' => [new \stdClass()]]],
            'shared not a boolean' => [['shared' => ['fixture' => 'yes']]],
            'shared_by_default not a boolean' => [['shared_by_default' => 'yes']],
        ];
    }
}
