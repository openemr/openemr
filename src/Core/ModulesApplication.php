<?php

/**
 * ModulesApplication class.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 *
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2019 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2024 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Core;

use Laminas\Mvc\Application;
use Laminas\Mvc\Service\ServiceManagerConfig;
use Laminas\ServiceManager\ServiceManager;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Core\ModuleLoadEvents;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

class ModulesApplication
{
    const MODULE_TYPE_CUSTOM = 0;
    const MODULE_TYPE_LAMINAS = 1;

    /**
     * Laminas modules OpenEMR no longer ships. Until its database upgrade has run, a site still lists them as
     * active, and Laminas throws for an active module that has no code. That would stop every page, the upgrade's
     * included. They also stay off when a site copies a release over its old files and keeps the old folder.
     */
    private const RETIRED_LAMINAS_MODULES = ['Ccr'];

    /**
     * The application reference pointer for the zend mvc modules application
     *
     * @var Application
     */
    private $application;

    /**
     * application.config.php as loaded, for the zend_modules Symfony seam.
     *
     * @var array<array-key, mixed>
     */
    private readonly array $applicationConfig;

    /**
     * @var list<array{name: string, directory: string, path: string, available: bool, error: string}>
     */
    private static array $failedZendModules = [];

    const CUSTOM_MODULE_BOOSTRAP_NAME = 'openemr.bootstrap.php';

    public function __construct(Kernel $kernel, string $webRootPath, string $modulePath, string $zendModulePath)
    {
        // Beware: default module path ends in a slash. Really should not but have to refactor to change..
        $zendConfigurationPath = $webRootPath . '/' . $modulePath . $zendModulePath;
        $customModulePath = $webRootPath . '/' . $modulePath . "custom_modules" . '/';
        $configuration = require $zendConfigurationPath . '/' . 'config/application.config.php';
        if (!is_array($configuration)) {
            throw new \UnexpectedValueException('zend_modules application.config.php did not return an array');
        }
        $this->applicationConfig = $configuration;

        // Prepare the service manager
        // We customize this and skip using the static Laminas\Mvc\Application::init in order to inject the
        // Symfony Kernel's EventListener that way we can bridge the two frameworks.
        $smConfig = $configuration['service_manager'] ?? [];
        $smConfig = new ServiceManagerConfig($smConfig);

        $serviceManager = new ServiceManager();
        $smConfig->configureServiceManager($serviceManager);
        $serviceManager->setService('ApplicationConfig', $configuration);
        $serviceManager->setService(EventDispatcherInterface::class, $kernel->getEventDispatcher());

        // Load modules
        $serviceManager->get('ModuleManager')->loadModules();

        // Prepare list of listeners to bootstrap
        $listenersFromAppConfig = $configuration['listeners'] ?? [];
        $config = $serviceManager->get('config');
        $listenersFromConfigService = is_array($config) ? $config['listeners'] ?? [] : [];

        $listeners = array_values(array_unique(array_filter(
            array_merge(
                is_array($listenersFromConfigService) ? $listenersFromConfigService : [],
                is_array($listenersFromAppConfig) ? $listenersFromAppConfig : [],
            ),
            is_string(...),
        )));

        $this->application = $serviceManager->get('Application')->bootstrap($listeners);

        // let's get our autoloader that people can tie into if they need it
        $autoloader = new ModulesClassLoader($webRootPath);
        $this->bootstrapCustomModules($autoloader, $kernel->getEventDispatcher(), $webRootPath, $customModulePath);
    }

    /**
     * Checks to see if the currently called script is a module script and whether it is allowed to be executed.
     * It relies on the $_SERVER['SCRIPT_NAME'] path which is established by the server not the calling client. It
     * checks against both laminas and custom modules. If the script is not allowed it throws an AccessDeniedException
     *
     * @param self::MODULE_TYPE_* $modType     The type of module this is (laminas or custom)
     * @param string $webRootPath The root filepath for the directory where OpenEMR is installed
     * @param string $modulePath  The path for the module folder location (laminas or custom)
     * @throws AccessDeniedException Thrown if this is a file in a module script directory and the module is not enabled.
     */
    public static function checkModuleScriptPathForEnabledModule($modType, $webRootPath, $modulePath): void
    {
        // as we do this we are going to do a security check against the current script name
        // if we are in a module
        $scriptName = $webRootPath . $_SERVER['SCRIPT_NAME'];
        if (str_starts_with($scriptName, (string) $modulePath)) {
            // the script being called is a custom module directory.
            $type = $modType == self::MODULE_TYPE_LAMINAS ? self::MODULE_TYPE_LAMINAS : '';

            $truncatedPath = substr($scriptName, strlen((string) $modulePath));
            $folderName = strtok($truncatedPath, '/');
            if ($folderName !== false) {
                $resultSet = sqlStatementNoLog($statement = "SELECT mod_name, mod_directory FROM modules "
                    . " WHERE (mod_active = 1 OR mod_ui_active = 1) AND type = ? AND mod_directory = ? ", [$type, $folderName]);
                $row = sqlFetchArray($resultSet);
                if (empty($row)) {
                    throw new AccessDeniedException("admin", "super", "Access to module path for disabled module is denied");
                }
            }
        }
    }


    /**
     * Grabs the actively enabled modules from the database and injects them into the system.
     * For the list of active modules you can see them from the modules installer tab, or by querying the modules table
     * Otherwise the modules are found inside the modules/zend_modules folder.  The uninstalled script will dynamically find them
     * in the filesystem. Enabled modules that no longer resolve in the filesystem are force-disabled so a stale
     * database row can not make every page unreachable.
     *
     * @param string $webRootPath
     * @param string $zendConfigurationPath
     * @param string[]|null $modulePaths
     * @return string[]
     */
    public static function oemr_zend_load_modules_from_db($webRootPath, $zendConfigurationPath, ?array $modulePaths = null): array
    {
        $zendConfigurationPathCheck = $zendConfigurationPath . DIRECTORY_SEPARATOR . "module";
        self::checkModuleScriptPathForEnabledModule(self::MODULE_TYPE_LAMINAS, $webRootPath, $zendConfigurationPathCheck);
        $modulePaths ??= self::getDefaultZendModulePaths($zendConfigurationPath);
        $db_modules = [];
        foreach (static::fetchEnabledZendModules() as $row) {
            $moduleName = $row['mod_name'] ?? null;
            if (!is_string($moduleName) || self::withoutRetiredLaminasModules([$moduleName]) === []) {
                continue;
            }
            $moduleDirectoryValue = $row['mod_directory'] ?? '';
            $moduleDirectory = is_string($moduleDirectoryValue) && $moduleDirectoryValue !== '' ? $moduleDirectoryValue : $moduleName;
            if (self::isZendModuleResolvable($moduleName, $modulePaths)) {
                $db_modules[] = $moduleName;
                continue;
            }

            ServiceContainer::getLogger()->error(
                'Laminas module is enabled but can not be resolved from the configured module paths. System will force disable module.',
                ['module' => $moduleName]
            );
            static::forceDisableZendModule($row['mod_id'] ?? null);
            self::$failedZendModules[] = [
                'name' => $moduleName,
                'directory' => $moduleDirectory,
                'path' => '',
                'available' => false,
                'error' => 'Module directory is missing from the configured module paths.',
            ];
        }
        return $db_modules;
    }

    /**
     * Drops the modules OpenEMR no longer ships from a list of active Laminas modules.
     *
     * @param array<string> $moduleNames
     * @return list<string>
     */
    public static function withoutRetiredLaminasModules(array $moduleNames): array
    {
        return array_values(array_diff($moduleNames, self::RETIRED_LAMINAS_MODULES));
    }

    /** @return list<array<mixed>> */
    protected static function fetchEnabledZendModules(): array
    {
        return QueryUtils::fetchRecordsNoLog(
            "SELECT mod_id, mod_name, mod_directory FROM modules WHERE mod_active = 1 AND type = 1 ORDER BY `mod_ui_order`, `date`"
        );
    }

    /**
     * SQL errors propagate consistently with the existing startup failure policy.
     *
     * @throws SqlQueryException
     */
    protected static function forceDisableZendModule(mixed $moduleId): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE modules SET mod_active = 0 WHERE mod_id = ? AND type = 1",
            [$moduleId],
            noLog: true
        );
    }

    /**
     * @return list<array{name: string, directory: string, path: string, available: bool, error: string}>
     */
    private static function consumeFailedZendModules(): array
    {
        $failedZendModules = self::$failedZendModules;
        self::$failedZendModules = [];
        return $failedZendModules;
    }

    /**
     * Checks whether a module name resolves to a loadable Laminas Module
     * class, archive, or Module.php file in one of the configured module paths.
     *
     * @param string[] $modulePaths
     */
    public static function isZendModuleResolvable(string $moduleName, array $modulePaths): bool
    {
        if ($moduleName === '') {
            return false;
        }

        if (class_exists($moduleName . '\\Module') || class_exists($moduleName)) {
            return true;
        }

        $moduleClassPath = str_replace('\\', DIRECTORY_SEPARATOR, $moduleName);
        foreach ($modulePaths as $modulePath) {
            if ($modulePath === '') {
                continue;
            }

            $moduleDirectory = rtrim($modulePath, '/\\') . DIRECTORY_SEPARATOR . $moduleClassPath;
            if (is_file($moduleDirectory . DIRECTORY_SEPARATOR . 'Module.php')) {
                return true;
            }
            if (extension_loaded('phar') && (is_file($moduleDirectory . '.phar') || is_file($moduleDirectory . '.tar'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string[]
     */
    private static function getDefaultZendModulePaths(string $zendConfigurationPath): array
    {
        $modulePaths = [$zendConfigurationPath . DIRECTORY_SEPARATOR . 'module'];
        if (OEGlobalsBag::getInstance()->hasKernel()) {
            $modulePaths[] = OEGlobalsBag::getInstance()->getKernel()->getVendorDir();
        } else {
            $modulePaths[] = $zendConfigurationPath . DIRECTORY_SEPARATOR . 'vendor';
        }

        return $modulePaths;
    }

    private function bootstrapCustomModules(
        ModulesClassLoader $classLoader,
        EventDispatcherInterface $eventDispatcher,
        string $webRootPath,
        string $customModulePath,
    ): void {
        self::checkModuleScriptPathForEnabledModule(self::MODULE_TYPE_CUSTOM, $webRootPath, $customModulePath);

        // We skip the audit log as it has no bearing on user activity and is core system related...
        $resultSet = sqlStatementNoLog($statement = "SELECT mod_name, mod_directory FROM modules WHERE mod_active = 1 AND type != 1 ORDER BY `mod_ui_order`, `date`");
        $db_modules = [];
        $failed_modules = [];
        while ($row = sqlFetchArray($resultSet)) {
            $modulePath = $customModulePath . $row['mod_directory'] . '/' . attr(self::CUSTOM_MODULE_BOOSTRAP_NAME);
            // 5 tries, 250 ms apart: a bootstrap file that is only briefly missing (for
            // example mid-deploy) gets up to a second to come back before the module is
            // force-disabled, while a truly missing one stalls this page by at most that
            // second instead of the old 15.
            if ($this->isFileReadableWithRetry($modulePath, 5, 250)) {
                $db_modules[] = ["name" => $row["mod_name"], "directory" => $row['mod_directory'], "path" => $customModulePath . $row['mod_directory'], "available" => true, "error" => ""];
            } else {
                // Can't include a missing bootstrap. Notify user and log the error.
                error_log("Custom module " . errorLogEscape($customModulePath . $row['mod_directory'])
                    . '/' . self::CUSTOM_MODULE_BOOSTRAP_NAME
                    . " is enabled but after 5 tries can not read the bootstrap script. System will force disable module.");
                $failed_modules[] = ["name" => $row["mod_name"], "directory" => $row['mod_directory'], "path" => $customModulePath . $row['mod_directory'], "available" => false, "error" => "Module is missing bootstrap."];
                // disable
                sqlStatementNoLog("UPDATE modules SET mod_active = 0 WHERE mod_directory = ? AND type != 1", [$row['mod_directory']]);
            }
        }
        foreach ($db_modules as $module) {
            // TODO: sjp Might be useful to fire event for each module. I envision a sort of system monitor to evaluate the health of the loaded modules.
            $this->loadCustomModule($classLoader, $module, $eventDispatcher);
        }
        $failed_modules = array_merge($failed_modules, self::consumeFailedZendModules());
        // Dispatch core event indicating that all modules have been loaded
        $eventDispatcher->dispatch(new ModuleLoadEvents($db_modules, $failed_modules), ModuleLoadEvents::MODULES_LOADED);
    }

    /**
     * @param int $retries How many times to try reading the file.
     * @param int $wait Milliseconds to wait between tries.
     */
    private function isFileReadableWithRetry(string $filePath, int $retries = 5, int $wait = 250): bool
    {
        for ($attempt = 1; $attempt <= $retries; $attempt++) {
            if (is_readable($filePath)) {
                return true;
            }
            if ($attempt === $retries) {
                break;
            }
            error_log("Custom module bootstrap file " . errorLogEscape($filePath) . " is not readable. Retry Count:" . errorLogEscape((string) $attempt));
            usleep($wait * 1000); // $wait is milliseconds; usleep() takes microseconds.
        }
        return false;
    }

    /**
     * @param array<string, mixed> $module
     */
    private function loadCustomModule(
        ModulesClassLoader $classLoader,
        array $module,
        EventDispatcherInterface $eventDispatcher,
    ): void {
        $bootstrapDir = $module['path'];
        if (!is_string($bootstrapDir)) {
            ServiceContainer::getLogger()->error('Custom module has no bootstrap path');
            return;
        }
        try {
            // the only thing in scope here is $module and $eventDispatcher which is ok for our bootstrap piece.
            // do we really want to just include a file??  Should we go all zend and actually force a class instantiation
            // here and then inject the EventDispatcher or even possibly the Symfony Kernel here?
            include $bootstrapDir . '/' . attr(self::CUSTOM_MODULE_BOOSTRAP_NAME);
        } catch (\Throwable $exception) {
            error_log(errorLogEscape($exception->getMessage()));
        }
    }

    public function run(): void
    {
        $this->application->run();
    }

    public function getServiceManager(): ServiceManager
    {
        return $this->application->getServiceManager();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getApplicationConfig(): array
    {
        return $this->applicationConfig;
    }

    /**
     * @return string|false The resolved module root path, or false if it cannot be resolved
     */
    private static function getModuleRootRealpath(): string|false
    {
        // realpath() normalizes directory separators, so forward slashes are platform-agnostic.
        return realpath(OEGlobalsBag::getInstance()->getProjectDir() . '/interface/modules');
    }

    /**
     * Checks to make sure the file originates in a module directory and is safe to include.
     *
     * @param string $file
     */
    public static function isSafeModuleFileForInclude($file): bool
    {
        $realpath = realpath($file);
        $moduleRootLocation = self::getModuleRootRealpath();
        // make sure we haven't left our root path ie interface folder
        return str_starts_with($realpath, $moduleRootLocation) && file_exists($realpath) && str_contains($realpath, ".php");
    }

    /**
     * Given a list of module files (javascript, css, etc) make sure they are locked down to be just inside the modules
     * folder.  The intent is to prevent module writers from including files outside the modules installation directory.
     * If the file exists and is inside the modules installation path it will be returned.  Otherwise it is filtered out
     * of the array list
     *
     * @param $files The list of files to safely filter
     */
    public static function filterSafeLocalModuleFiles(array $files): array
    {
        if (!empty($files)) {
            // for safety we only allow the scripts to be from the local filesystem for now
            $globalsBag = OEGlobalsBag::getInstance();
            $projectDir = $globalsBag->getProjectDir();
            $webRoot = $globalsBag->getWebRoot();
            $moduleRootLocation = self::getModuleRootRealpath();
            // realpath() of the modules directory can fail (missing tree, permissions);
            // without a module root, nothing can be on the safelist.
            if ($moduleRootLocation === false) {
                return [];
            }
            $filteredFiles = array_filter(array_map(function ($scriptSrc) use ($projectDir, $webRoot, $moduleRootLocation): ?string {
                // Callers can pass arbitrary array elements; parse_url would raise TypeError
                // on a non-string. Fail closed before touching anything else.
                if (!is_string($scriptSrc)) {
                    return null;
                }
                // scripts that have any kind of parameters in them such as a cache buster mess up finding the real path
                // we need to strip that out and then check against the real path
                $scriptSrcPath = parse_url($scriptSrc, PHP_URL_PATH);
                // parse_url returns null/false for malformed inputs (e.g. an absolute URL
                // with no path); fail closed for those too.
                if (!is_string($scriptSrcPath) || $scriptSrcPath === '') {
                    return null;
                }
                // need to remove the web root as that is included in the $scriptSrc and also in the fileroot
                $pos = stripos($scriptSrcPath, $webRoot);
                if ($pos !== false) {
                    $scriptSrcPathWithoutWebroot = substr_replace($scriptSrcPath, '', $pos, strlen($webRoot));
                } else {
                    $scriptSrcPathWithoutWebroot = $scriptSrcPath;
                }
                $realPath = realpath($projectDir . $scriptSrcPathWithoutWebroot);

                // realpath returns false for non-existent paths (e.g. an attacker-controlled
                // redirect like /etc/passwd that doesn't resolve under the modules tree);
                // bail before str_starts_with raises TypeError on the false argument.
                if ($realPath === false) {
                    return null;
                }

                // make sure we haven't left our root path ie interface folder
                if (str_starts_with($realPath, $moduleRootLocation) && file_exists($realPath)) {
                    return $scriptSrc;
                }
                return null;
            }, $files), fn($script): bool => !empty($script));
        } else {
            $filteredFiles = [];
        }
        return $filteredFiles;
    }
}
