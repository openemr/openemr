<?php

/**
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 *
 * @author    OpenEMR contributors
 * @copyright Copyright (c) 2026 OpenEMR contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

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

        /** @var list<mixed> */
        public static array $updates = [];

        public static function reset(): void
        {
            self::$rows = [];
            self::$updates = [];
        }
    }

    // Stub the unqualified database functions ModulesApplication uses, in the
    // same namespace as the code under test so PHP resolves to these before the
    // global fallback. Guarded so the isolated suite can share a process.
    if (!function_exists('OpenEMR\\Core\\sqlStatementNoLog')) {
        /** @param array<mixed>|false $binds */
        function sqlStatementNoLog(
            string $statement,
            array|false $binds = false,
            bool $throw_exception_on_error = false
        ): ?ModulesApplicationTestSqlResult {
            if (str_contains($statement, 'SELECT mod_id, mod_name FROM modules')) {
                return new ModulesApplicationTestSqlResult(ModulesApplicationTestSqlState::$rows);
            }
            if (str_contains($statement, 'UPDATE modules SET mod_active = 0')) {
                ModulesApplicationTestSqlState::$updates[] = $binds;
                return null;
            }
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
    use OpenEMR\Core\ModulesApplication;
    use OpenEMR\Core\ModulesApplicationTestSqlState;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\Filesystem\Filesystem;

    #[Group('isolated')]
    #[Group('core')]
    class ModulesApplicationIsolatedTest extends TestCase
    {
        private string $temporaryDirectory;

        protected function setUp(): void
        {
            ModulesApplicationTestSqlState::reset();
            $this->temporaryDirectory = sys_get_temp_dir() . '/openemr-modules-test-' . uniqid();
            mkdir($this->temporaryDirectory, 0777, true);
        }

        protected function tearDown(): void
        {
            (new Filesystem())->remove($this->temporaryDirectory);
            ModulesApplicationTestSqlState::reset();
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
        }

        public function testMissingZendModuleIsDisabledLoggedAndOmitted(): void
        {
            $zendConfigurationPath = $this->temporaryDirectory . '/zend_modules';
            $coreModulePath = $zendConfigurationPath . '/module';
            $vendorPath = $this->temporaryDirectory . '/vendor';
            $this->createModule($coreModulePath . '/ExistingModule');
            mkdir($vendorPath, 0777, true);

            ModulesApplicationTestSqlState::$rows = [
                ['mod_id' => 11, 'mod_name' => 'ExistingModule'],
                ['mod_id' => 22, 'mod_name' => 'Multipledb'],
            ];

            $errorLog = $this->temporaryDirectory . '/php-error.log';
            $previousErrorLog = ini_set('error_log', $errorLog);
            try {
                $modules = ModulesApplication::oemr_zend_load_modules_from_db(
                    '',
                    $zendConfigurationPath,
                    [$coreModulePath, $vendorPath]
                );
            } finally {
                ini_set('error_log', $previousErrorLog === false ? '' : $previousErrorLog);
            }

            $this->assertSame(['ExistingModule'], $modules);
            $this->assertSame([[22]], ModulesApplicationTestSqlState::$updates);
            $this->assertStringContainsString('Multipledb', (string) file_get_contents($errorLog));
            $this->assertStringContainsString('force disable', (string) file_get_contents($errorLog));
        }

        private function createModule(string $directory): void
        {
            mkdir($directory, 0777, true);
            file_put_contents($directory . '/Module.php', '<?php // test fixture');
        }
    }
}
