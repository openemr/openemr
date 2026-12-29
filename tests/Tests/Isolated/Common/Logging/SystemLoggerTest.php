<?php

/**
 * Checks that SystemLogger reads its threshold from the globals at log time.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging;

use Monolog\Level;
use OpenEMR\Common\Logging\SystemLogger;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SystemLoggerTest extends TestCase
{
    private string $logFile;
    private string|false $previousErrorLog;
    private mixed $previousSetting;
    private bool $hadSetting;

    protected function setUp(): void
    {
        $filesystem = new Filesystem();
        $this->logFile = $filesystem->tempnam(sys_get_temp_dir(), 'system-logger-test-');
        $this->previousErrorLog = ini_set('error_log', $this->logFile);
        $this->hadSetting = OEGlobalsBag::getInstance()->has('system_error_logging');
        $this->previousSetting = OEGlobalsBag::getInstance()->get('system_error_logging');
    }

    protected function tearDown(): void
    {
        // Remove a setting the test created, so has() reports what it did before.
        if ($this->hadSetting) {
            OEGlobalsBag::getInstance()->set('system_error_logging', $this->previousSetting);
        } else {
            OEGlobalsBag::getInstance()->remove('system_error_logging');
        }
        if ($this->previousErrorLog !== false) {
            ini_set('error_log', $this->previousErrorLog);
        }
        (new Filesystem())->remove($this->logFile);
    }

    public function testDebugSettingLoadedAfterConstructionEnablesDebug(): void
    {
        $this->logToFile();
        OEGlobalsBag::getInstance()->set('system_error_logging', 'WARNING');
        $logger = new SystemLogger();

        OEGlobalsBag::getInstance()->set('system_error_logging', SystemLogger::LOG_LEVEL_DEBUG);
        $logger->debug('debug after settings load');

        $this->assertStringContainsString('debug after settings load', $this->readLog());
    }

    public function testWarningSettingLoadedAfterConstructionSuppressesDebug(): void
    {
        $this->logToFile();
        OEGlobalsBag::getInstance()->set('system_error_logging', SystemLogger::LOG_LEVEL_DEBUG);
        $logger = new SystemLogger();

        OEGlobalsBag::getInstance()->set('system_error_logging', 'WARNING');
        $logger->debug('suppressed debug');
        $logger->warning('kept warning');

        $log = $this->readLog();
        $this->assertStringNotContainsString('suppressed debug', $log);
        $this->assertStringContainsString('kept warning', $log);
    }

    public function testExplicitLevelIgnoresSetting(): void
    {
        $this->logToFile();
        $logger = new SystemLogger(Level::Warning);

        OEGlobalsBag::getInstance()->set('system_error_logging', SystemLogger::LOG_LEVEL_DEBUG);
        $logger->debug('explicit level debug');
        $logger->warning('explicit level warning');

        $log = $this->readLog();
        $this->assertStringContainsString('explicit level warning', $log);
        $this->assertStringNotContainsString('explicit level debug', $log);
    }

    /**
     * PHPUnit 12 points error_log to its own capture while the test method runs, so set it here, not in setUp().
     */
    private function logToFile(): void
    {
        ini_set('error_log', $this->logFile);
    }

    private function readLog(): string
    {
        return (new Filesystem())->readFile($this->logFile);
    }
}
