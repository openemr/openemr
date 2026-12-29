<?php

/**
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 *
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core\Autoloaded {
    final class Module
    {
    }
}

namespace OpenEMR\Core {
    final class ModulesApplicationTestSqlResult
    {
        /** @param list<array<string, mixed>> $rows */
        public function __construct(private array $rows)
        {
        }

        /** @return array<string, mixed>|false */
        public function fetchArray(): array|false
        {
            return array_shift($this->rows) ?? false;
        }
    }

    final class ModulesApplicationTestSqlState
    {
        /** @var list<array<string, mixed>> */
        public static array $rows = [];

        public static function reset(): void
        {
            self::$rows = [];
        }
    }

    // Stub the unqualified database functions ModulesApplication uses, in the
    // same namespace as the code under test so PHP resolves to these before the
    // global fallback. Guarded so the isolated suite can share a process.
    if (!function_exists('OpenEMR\\Core\\sqlStatementNoLog')) {
        /**
         * @param array<mixed>|false $binds
         * @phpstan-impure
         */
        function sqlStatementNoLog(
            string $statement,
            array|false $binds = false,
            bool $throw_exception_on_error = false
        ): ModulesApplicationTestSqlResult {
            return new ModulesApplicationTestSqlResult([]);
        }
    }

    if (!function_exists('OpenEMR\\Core\\sqlFetchArray')) {
        /** @return array<string, mixed>|false */
        function sqlFetchArray(mixed $resultSet): array|false
        {
            return $resultSet instanceof ModulesApplicationTestSqlResult ? $resultSet->fetchArray() : false;
        }
    }
}

namespace OpenEMR\Tests\Isolated\Core {
    use OpenEMR\BC\ServiceContainer;
    use OpenEMR\Core\ModulesApplication;
    use OpenEMR\Core\ModulesApplicationTestSqlState;
    use OpenEMR\Core\ModulesClassLoader;
    use OpenEMR\Events\Core\ModuleLoadEvents;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;
    use Psr\Log\AbstractLogger;
    use Psr\Log\LoggerInterface;
    use Psr\Log\LogLevel;
    use ReflectionClass;
    use ReflectionMethod;
    use Symfony\Component\EventDispatcher\EventDispatcher;
    use Symfony\Component\Filesystem\Filesystem;

    final class ModulesApplicationTestAdodb
    {
        /** @var list<array{statement: string, binds: mixed}> */
        public array $executeNoLogCalls = [];

        public function executeNoLog(string $statement, mixed $binds = false): \stdClass
        {
            $this->executeNoLogCalls[] = ['statement' => $statement, 'binds' => $binds];
            return new \stdClass();
        }
    }

    final class ProductionModulesApplication extends ModulesApplication
    {
        public static function forceDisableZendModuleForTest(mixed $moduleId): void
        {
            static::forceDisableZendModule($moduleId);
        }
    }

    final class TestableModulesApplication extends ModulesApplication
    {
        /** @var list<mixed> */
        private static array $disabledModuleIds = [];

        public static function reset(): void
        {
            self::$disabledModuleIds = [];
        }

        /** @return list<mixed> */
        public static function disabledModuleIds(): array
        {
            return self::$disabledModuleIds;
        }

        protected static function fetchEnabledZendModules(): array
        {
            return ModulesApplicationTestSqlState::$rows;
        }

        protected static function forceDisableZendModule(mixed $moduleId): void
        {
            self::$disabledModuleIds[] = $moduleId;
        }
    }

    #[Group('isolated')]
    #[Group('core')]
    class ModulesApplicationIsolatedTest extends TestCase
    {
        private string $temporaryDirectory;

        protected function setUp(): void
        {
            ModulesApplicationTestSqlState::reset();
            TestableModulesApplication::reset();
            ServiceContainer::reset();
            $this->temporaryDirectory = sys_get_temp_dir() . '/openemr-modules-test-' . uniqid();
            mkdir($this->temporaryDirectory, 0777, true);
        }

        protected function tearDown(): void
        {
            (new Filesystem())->remove($this->temporaryDirectory);
            ModulesApplicationTestSqlState::reset();
            TestableModulesApplication::reset();
            ServiceContainer::reset();
        }

        public function testZendModuleResolutionChecksConfiguredModulePaths(): void
        {
            $coreModulePath = $this->temporaryDirectory . '/module';
            $vendorPath = $this->temporaryDirectory . '/vendor';
            $this->createModule($coreModulePath . '/ExistingModule');
            $this->createModule($vendorPath . '/Vendor/NamespacedModule');

            $modulePaths = [$coreModulePath, $vendorPath];

            $this->assertTrue(ModulesApplication::isZendModuleResolvable('ExistingModule', $modulePaths));
            $this->assertTrue(ModulesApplication::isZendModuleResolvable('Vendor\\NamespacedModule', $modulePaths));
            $this->assertFalse(ModulesApplication::isZendModuleResolvable('Multipledb', $modulePaths));

            mkdir($coreModulePath . '/EmptyModuleDir', 0777, true);
            $this->assertFalse(ModulesApplication::isZendModuleResolvable('EmptyModuleDir', $modulePaths));

            $autoloadedModule = __NAMESPACE__ . '\\Autoloaded';
            $this->assertTrue(ModulesApplication::isZendModuleResolvable($autoloadedModule, []));
            $this->assertTrue(ModulesApplication::isZendModuleResolvable($autoloadedModule . '\\Module', []));
        }

        public function testZendModuleArchives(): void
        {
            if (!extension_loaded('phar')) {
                self::markTestSkipped('Phar is required for module archives.');
            }
            foreach (['phar', 'tar'] as $extension) {
                $path = $this->temporaryDirectory . '/Reports.' . $extension;
                touch($path);
                $this->assertTrue(ModulesApplication::isZendModuleResolvable('Reports', [$this->temporaryDirectory]));
                unlink($path);
            }
        }

        public function testMissingZendModuleIsDisabledLoggedOmittedAndReported(): void
        {
            $zendConfigurationPath = $this->temporaryDirectory . '/zend_modules';
            $coreModulePath = $zendConfigurationPath . '/module';
            $vendorPath = $this->temporaryDirectory . '/vendor';
            $this->createModule($coreModulePath . '/ExistingModule');
            $this->createModule($coreModulePath . '/Ccr');
            mkdir($vendorPath, 0777, true);

            ModulesApplicationTestSqlState::$rows = [
                ['mod_id' => 11, 'mod_name' => 'ExistingModule', 'mod_directory' => 'ExistingModule'],
                ['mod_id' => 17, 'mod_name' => 'Ccr', 'mod_directory' => 'Ccr'],
                ['mod_id' => 22, 'mod_name' => 'Multipledb', 'mod_directory' => 'Multipledb'],
            ];

            $logger = new class extends AbstractLogger {
                /** @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}> */
                public array $records = [];

                /** @param array<mixed> $context */
                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
                }
            };
            ServiceContainer::override(LoggerInterface::class, $logger);

            $modules = TestableModulesApplication::oemr_zend_load_modules_from_db(
                '',
                $zendConfigurationPath,
                [$coreModulePath, $vendorPath]
            );

            $this->assertSame(['ExistingModule'], $modules);
            $this->assertSame([22], TestableModulesApplication::disabledModuleIds());
            $this->assertCount(1, $logger->records);
            $this->assertSame(LogLevel::ERROR, $logger->records[0]['level']);
            $this->assertSame('Multipledb', $logger->records[0]['context']['module'] ?? null);
            $this->assertStringContainsString('force disable', (string) $logger->records[0]['message']);

            $moduleStatuses = $this->captureModulesLoadedEvent();
            $failedModule = null;
            foreach ($moduleStatuses as $moduleStatus) {
                if (is_array($moduleStatus) && ($moduleStatus['name'] ?? null) === 'Multipledb') {
                    $failedModule = $moduleStatus;
                }
            }

            $this->assertIsArray($failedModule);
            $this->assertSame('Multipledb', $failedModule['directory']);
            $this->assertSame('', $failedModule['path']);
            $this->assertFalse($failedModule['available']);
            $this->assertSame('Module directory is missing from the configured module paths.', $failedModule['error']);
        }

        public function testForceDisableZendModuleUsesUnloggedUpdate(): void
        {
            if (!defined('OPENEMR_STATIC_ANALYSIS')) {
                define('OPENEMR_STATIC_ANALYSIS', true);
            }

            $database = new ModulesApplicationTestAdodb();
            $hadAdodb = array_key_exists('adodb', $GLOBALS);
            $previousAdodb = $GLOBALS['adodb'] ?? null;
            $adodb = is_array($previousAdodb) ? $previousAdodb : [];
            $adodb['db'] = $database;
            $GLOBALS['adodb'] = $adodb;
            try {
                ProductionModulesApplication::forceDisableZendModuleForTest(22);
            } finally {
                if ($hadAdodb) {
                    $GLOBALS['adodb'] = $previousAdodb;
                } else {
                    unset($GLOBALS['adodb']);
                }
            }

            $this->assertSame(
                [[
                    'statement' => 'UPDATE modules SET mod_active = 0 WHERE mod_id = ? AND type = 1',
                    'binds' => [22],
                ]],
                $database->executeNoLogCalls
            );
        }

        /** @return array<mixed> */
        private function captureModulesLoadedEvent(): array
        {
            $applicationReflection = new ReflectionClass(ModulesApplication::class);
            $application = $applicationReflection->newInstanceWithoutConstructor();
            $classLoaderReflection = new ReflectionClass(ModulesClassLoader::class);
            $classLoader = $classLoaderReflection->newInstanceWithoutConstructor();

            $dispatcher = new EventDispatcher();
            /** @var array<mixed> $moduleStatuses */
            $moduleStatuses = [];
            $dispatcher->addListener(
                ModuleLoadEvents::MODULES_LOADED,
                static function (ModuleLoadEvents $event) use (&$moduleStatuses): void {
                    $moduleStatuses = $event->getModulesLoadStatus();
                }
            );

            $method = new ReflectionMethod(ModulesApplication::class, 'bootstrapCustomModules');
            $method->invoke(
                $application,
                $classLoader,
                $dispatcher,
                '',
                $this->temporaryDirectory . '/custom_modules/'
            );

            return $moduleStatuses;
        }

        private function createModule(string $directory): void
        {
            mkdir($directory, 0777, true);
            file_put_contents($directory . '/Module.php', '<?php // test fixture');
        }
    }
}
