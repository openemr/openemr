<?php

/**
 * Generalized service configuration
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

use Firehed\Container\TypedContainerInterface as TC;
use GuzzleHttp\{
    Client,
    ClientInterface,
    RequestOptions,
};
use Lcobucci\Clock\SystemClock;
use League\Flysystem\{
    Filesystem,
    Local\LocalFilesystemAdapter,
};
use Monolog\{
    Formatter\LineFormatter,
    Handler\ErrorLogHandler,
    Level,
    Logger,
    Processor\PsrLogMessageProcessor,
};
use OpenEMR\BC\FallbackRouter;
use OpenEMR\Common\Http\Psr17Factory;
use OpenEMR\Common\Installer\InstallerInterface;
use OpenEMR\Core\{
    ErrorHandler,
    ErrorHandlingMode,
};
use OpenEMR\Http\Controller\CoreHealthController;
use OpenEMR\Http\Middleware\PluginAuthMiddleware;
use OpenEMR\Http\PrimaryRouter;
use OpenEMR\Plugin\EnabledPluginsFile;
use OpenEMR\Plugin\PluginAuth;
use OpenEMR\Plugin\PluginRegistry;
use OpenEMR\Plugin\RouteDefinition;
use OpenEMR\Services;
use OpenEMR\Services\Storage\{
    Location,
    Manager,
    ManagerInterface,
};
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Http\Message\{
    ResponseFactoryInterface,
    StreamFactoryInterface,
};

return [
    // Error handling
    ErrorHandler::class => fn (TC $c): ErrorHandler => new ErrorHandler(
        logger: $c->get(LoggerInterface::class),
        errorMode: $c->get(ErrorHandlingMode::class),
        rf: $c->get(ResponseFactoryInterface::class),
        sf: $c->get(StreamFactoryInterface::class),
        // Once there are more well-defined environments, set this using them
        shouldDisplayErrors: false,
    ),
    ErrorHandlingMode::class => ErrorHandlingMode::Throw,

    // Filesystem abstraction
    ManagerInterface::class => Manager::class,
    Manager::class => function (TC $c): Manager {
        $siteDir = sprintf('%s/sites/%s', $c->getString('installRoot'), $c->getString('OPENEMR_SITE'));
        $m = new Manager();
        // For now, use the default paths on the local FS. Eventually this will
        // support more customization.
        foreach (Location::cases() as $location) {
            $path = sprintf('%s/%s', $siteDir, $location->getDefaultPath());
            $m->register($location, new Filesystem(new LocalFilesystemAdapter($path)));
        }
        return $m;
    },

    // Logging
    FallbackRouter::class => fn (TC $c): FallbackRouter => new FallbackRouter(
        installRoot: $c->getString('installRoot'),
        logger: $c->get(LoggerInterface::class),
    ),

    // Front-controller contribution packages (RFC #16976)
    // Enable list is DB-free: sites/{OPENEMR_SITE}/plugins.enabled.php
    EnabledPluginsFile::class => fn (TC $c): EnabledPluginsFile => new EnabledPluginsFile(
        siteDir: sprintf('%s/sites/%s', $c->getString('installRoot'), $c->getString('OPENEMR_SITE')),
    ),

    PluginAuthMiddleware::class => fn (TC $c): PluginAuthMiddleware => new PluginAuthMiddleware(
        logger: $c->get(LoggerInterface::class),
    ),

    CoreHealthController::class => fn (): CoreHealthController => new CoreHealthController(),

    PluginRegistry::class => fn (TC $c): PluginRegistry => new PluginRegistry(
        enabledPluginsFile: $c->get(EnabledPluginsFile::class),
        logger: $c->get(LoggerInterface::class),
        installRoot: $c->getString('installRoot'),
        coreRoutes: [
            new RouteDefinition(
                name: 'oe_core_health',
                path: '/_oe/_core/health',
                methods: ['GET'],
                controller: CoreHealthController::class,
                auth: PluginAuth::None,
                csrf: false,
                pluginId: null,
            ),
        ],
    ),

    PrimaryRouter::class => function (TC $c): PrimaryRouter {
        /** @var ContainerInterface $container */
        $container = $c;

        return new PrimaryRouter(
            pluginRegistry: $c->get(PluginRegistry::class),
            authMiddleware: $c->get(PluginAuthMiddleware::class),
            logger: $c->get(LoggerInterface::class),
            controllerResolver: static function (string $class) use ($container): object {
                if ($container->has($class)) {
                    $resolved = $container->get($class);
                    if (!is_object($resolved)) {
                        throw new \RuntimeException('Controller service did not resolve to an object');
                    }

                    return $resolved;
                }
                if (!class_exists($class)) {
                    throw new \RuntimeException('Controller class not found: ' . $class);
                }

                // Zero-arg fallback for canary controllers not yet compiled into the container.
                return new $class();
            },
        );
    },

    InstallerInterface::class => Installer::class,
    Installer::class => fn (TC $c): Installer => new Installer([], $c->get(LoggerInterface::class)),

    Level::class => fn (TC $c): Level => Level::fromName($c->get('LOG_LEVEL')),
    Logger::class => function (TC $c): Logger {
        // Duplicated from setup in SystemLogger (for now)
        $logger = new Logger('OpenEMR');
        $handler = new ErrorLogHandler(ErrorLogHandler::OPERATING_SYSTEM, $c->get(Level::class));
        $formatter = new LineFormatter("%channel%.%level_name%: %message% %context% %extra%");
        $formatter->includeStacktraces(true);
        $handler->setFormatter($formatter);
        $logger->pushHandler($handler);
        $logger->pushProcessor(new PsrLogMessageProcessor(removeUsedContextFields: true));
        return $logger;
    },

    Psr17Factory::class,

    // In addition to raw PSR-18 (in config/psr.php), also expose Guzzle's
    // ClientInterface for its convenience APIs. At present, these resolve the
    // same thing, but the PSR-18 could (if for some reason we wanted to)
    // provide a different implementation in the future.
    ClientInterface::class => Client::class,
    Client::class => fn (): Client => new Client([
        // PSR-18 makes no rule about following redirects either way
        RequestOptions::ALLOW_REDIRECTS => true,
        // Establish _some_ baseline timeouts
        RequestOptions::CONNECT_TIMEOUT => 5,
        RequestOptions::TIMEOUT => 15,
        // This is to be strictly compliant with PSR-18.
        RequestOptions::HTTP_ERRORS => false,
    ]),

    SystemClock::class => fn (): SystemClock => SystemClock::fromSystemTimezone(),

    // General services
    Services\CodeTypes\CodeTypeMappingUpdater::class,
];
