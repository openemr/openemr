<?php

/**
 * Sends a failed request through the real Application module and checks what
 * the error page shows and what reaches the log.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core;

use Laminas\ModuleManager\ModuleManager;
use Laminas\Mvc\Application;
use Laminas\Mvc\MvcEvent;
use Laminas\Mvc\Service\ServiceManagerConfig;
use Laminas\ServiceManager\ServiceManager;
use Laminas\View\Model\ViewModel;
use Laminas\View\Renderer\RendererInterface;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEEnvBag;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Tests\Isolated\Billing\Statement\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[Group('isolated')]
#[Group('core')]
final class LaminasErrorPageTest extends TestCase
{
    private const SQL = 'SELECT secret_column FROM secret_table';

    private ?string $originalEnvironment = null;

    private bool $originalTranslationSetting = false;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $env = OEEnvBag::getInstance();
        $this->originalEnvironment = $env->has('OPENEMR__ENVIRONMENT') ? $env->getString('OPENEMR__ENVIRONMENT') : null;
        // The page layout translates its title, which would query the database.
        $globals = OEGlobalsBag::getInstance();
        $this->originalTranslationSetting = $globals->getBoolean('disable_translation');
        $globals->set('disable_translation', true);
        $this->logger = new RecordingLogger();
        ServiceContainer::reset();
        ServiceContainer::override(LoggerInterface::class, $this->logger);
    }

    protected function tearDown(): void
    {
        ServiceContainer::reset();
        OEGlobalsBag::getInstance()->set('disable_translation', $this->originalTranslationSetting);
        $this->setEnvironment($this->originalEnvironment);
    }

    #[DataProvider('failureProvider')]
    public function testHidesExceptionDetailsOutsideDevelopment(string $eventName, string $error, string $heading): void
    {
        foreach ([null, '', 'production'] as $environment) {
            $page = $this->renderFailure($environment, $eventName, $error, $this->failure());

            $this->assertStringContainsString($heading, $page);
            $this->assertStringNotContainsString(self::SQL, $page);
            $this->assertStringNotContainsString('Query failed', $page);
            $this->assertStringNotContainsString(\RuntimeException::class, $page);
            $this->assertStringNotContainsString(basename(__FILE__), $page);
        }
    }

    #[DataProvider('failureProvider')]
    public function testShowsExceptionDetailsInDevelopment(string $eventName, string $error, string $heading): void
    {
        $page = $this->renderFailure('dev', $eventName, $error, $this->failure());

        $this->assertStringContainsString($heading, $page);
        $this->assertStringContainsString('Query failed', $page);
        $this->assertStringContainsString(self::SQL, $page);
    }

    #[DataProvider('failureProvider')]
    public function testLogsTheExceptionOnce(string $eventName, string $error, string $heading): void
    {
        $exception = $this->failure();

        $page = $this->renderFailure(null, $eventName, $error, $exception);

        $this->assertStringContainsString($heading, $page);
        $this->assertSame(
            [[LogLevel::CRITICAL, 'Uncaught exception in a Laminas module', ['exception' => $exception]]],
            $this->logger->records,
        );
    }

    public function testLogsNothingForAnUnknownUrl(): void
    {
        $page = $this->renderFailure(null, MvcEvent::EVENT_DISPATCH_ERROR, Application::ERROR_ROUTER_NO_MATCH, null);

        $this->assertStringContainsString('A 404 error occurred', $page);
        $this->assertSame([], $this->logger->records);
    }

    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function failureProvider(): array
    {
        return [
            'controller throws' => [MvcEvent::EVENT_DISPATCH_ERROR, Application::ERROR_EXCEPTION, 'An error occurred'],
            'view throws' => [MvcEvent::EVENT_RENDER_ERROR, Application::ERROR_EXCEPTION, 'An error occurred'],
            'controller is invalid' => [
                MvcEvent::EVENT_DISPATCH_ERROR,
                Application::ERROR_CONTROLLER_INVALID,
                'A 404 error occurred',
            ],
        ];
    }

    private function failure(): \RuntimeException
    {
        return new \RuntimeException('Query failed', 0, new \RuntimeException(self::SQL));
    }

    private function renderFailure(?string $environment, string $eventName, string $error, ?\Throwable $exception): string
    {
        $this->setEnvironment($environment);
        $services = $this->loadApplicationModule();
        $application = $services->get('Application');
        $this->assertInstanceOf(Application::class, $application);
        $application->bootstrap();

        $event = $application->getMvcEvent();
        $event->setName($eventName);
        $event->setError($error);
        if ($exception instanceof \Throwable) {
            $event->setParam('exception', $exception);
        }
        $application->getEventManager()->triggerEvent($event);

        $model = $event->getResult();
        $this->assertInstanceOf(ViewModel::class, $model);
        $renderer = $services->get('ViewRenderer');
        $this->assertInstanceOf(RendererInterface::class, $renderer);

        return $renderer->render($model);
    }

    /** Takes the same steps as ModulesApplication, with no database. */
    private function loadApplicationModule(): ServiceManager
    {
        $services = new ServiceManager();
        (new ServiceManagerConfig([]))->configureServiceManager($services);
        $services->setService('ApplicationConfig', [
            'modules' => ['Laminas\\Router', 'Laminas\\Validator', 'Laminas\\Form', 'Application'],
            'module_listener_options' => [
                'config_glob_paths' => [],
                'module_paths' => [dirname(__DIR__, 4) . '/interface/modules/zend_modules/module'],
            ],
            'service_manager' => [],
        ]);
        $services->setService(EventDispatcherInterface::class, new EventDispatcher());
        $moduleManager = $services->get('ModuleManager');
        $this->assertInstanceOf(ModuleManager::class, $moduleManager);
        $moduleManager->loadModules();

        return $services;
    }

    private function setEnvironment(?string $environment): void
    {
        $env = OEEnvBag::getInstance();
        if ($environment === null) {
            $env->remove('OPENEMR__ENVIRONMENT');
            return;
        }
        $env->set('OPENEMR__ENVIRONMENT', $environment);
    }
}
