<?php

/**
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 *
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Core {
    use OpenEMR\Tests\Isolated\Common\Database\FakeRecordSet;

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
        ): FakeRecordSet {
            return new FakeRecordSet([]);
        }
    }

    if (!function_exists('OpenEMR\\Core\\sqlFetchArray')) {
        /** @return array<string, mixed>|false */
        function sqlFetchArray(mixed $resultSet): array|false
        {
            return $resultSet instanceof FakeRecordSet ? $resultSet->FetchRow() : false;
        }
    }
}

namespace OpenEMR\Tests\Isolated\Core {
    use OpenEMR\BC\ServiceContainer;
    use OpenEMR\Core\ModulesApplication;
    use OpenEMR\Core\ModulesClassLoader;
    use OpenEMR\Events\Core\ModuleLoadEvents;
    use OpenEMR\Tests\Isolated\Common\Database\FakeAuditedConnection;
    use OpenEMR\Tests\Isolated\Common\Database\FakeRecordSet;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;
    use Psr\Log\AbstractLogger;
    use Psr\Log\LoggerInterface;
    use Psr\Log\LogLevel;
    use ReflectionClass;
    use ReflectionMethod;
    use Symfony\Component\EventDispatcher\EventDispatcher;
    use Symfony\Component\Filesystem\Filesystem;

    #[Group('isolated')]
    #[Group('core')]
    class ModulesApplicationIsolatedTest extends TestCase
    {
        private string $temporaryDirectory;

        protected function setUp(): void
        {
            TestableModulesApplication::reset();
            ServiceContainer::reset();
            $this->temporaryDirectory = sys_get_temp_dir() . '/openemr-modules-test-' . uniqid();
            mkdir($this->temporaryDirectory, 0777, true);
        }

        protected function tearDown(): void
        {
            (new Filesystem())->remove($this->temporaryDirectory);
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

            TestableModulesApplication::$rows = [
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
            $this->assertSame([22], TestableModulesApplication::$disabledModuleIds);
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

            $database = new FakeAuditedConnection();
            $database->result = new FakeRecordSet([]);
            $hadAdodb = array_key_exists('adodb', $GLOBALS);
            $previousAdodb = $GLOBALS['adodb'] ?? null;
            $adodb = is_array($previousAdodb) ? $previousAdodb : [];
            $adodb['db'] = $database;
            $GLOBALS['adodb'] = $adodb;
            try {
                (new ReflectionMethod(ModulesApplication::class, 'forceDisableZendModule'))->invoke(null, 22);
            } finally {
                if ($hadAdodb) {
                    $GLOBALS['adodb'] = $previousAdodb;
                } else {
                    unset($GLOBALS['adodb']);
                }
            }

            $this->assertSame(
                [[
                    'UPDATE modules SET mod_active = 0 WHERE mod_id = ? AND type = 1',
                    [22],
                ]],
                $database->noLogCalls
            );
        }

        public function testModulesLoadedEventHasNoEmptyEntryWhenNothingFailed(): void
        {
            // No enabled custom modules (the sqlStatementNoLog stub returns no rows)
            // and no failed Laminas modules, so the event must list nothing at all:
            // the failure list used to start with an empty array entry.
            $this->assertSame([], $this->captureModulesLoadedEvent());
        }

        public function testMissingBootstrapRetryWaitIsMillisecondsNotSeconds(): void
        {
            $application = (new ReflectionClass(ModulesApplication::class))
                ->newInstanceWithoutConstructor();
            $method = new ReflectionMethod(ModulesApplication::class, 'isFileReadableWithRetry');

            $readableFile = $this->temporaryDirectory . '/openemr.bootstrap.php';
            touch($readableFile);
            $this->assertTrue($method->invoke($application, $readableFile, 5, 250));

            // 2 tries with a 25 ms wait between them: about 25 ms in total. The old
            // usleep($wait * 100000) turned that wait into 2.5 seconds per try.
            $startedAt = microtime(true);
            $readable = $method->invoke(
                $application,
                $this->temporaryDirectory . '/missing/openemr.bootstrap.php',
                2,
                25
            );
            $elapsed = microtime(true) - $startedAt;

            $this->assertFalse($readable);
            $this->assertGreaterThanOrEqual(0.02, $elapsed);
            $this->assertLessThan(1.0, $elapsed);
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
