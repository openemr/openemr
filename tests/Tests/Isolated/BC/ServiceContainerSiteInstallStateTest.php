<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eric Stern <erics@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR <https://opencoreemr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\BC;

use LogicException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEEnvBag;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[BackupGlobals(true)]
final class ServiceContainerSiteInstallStateTest extends TestCase
{
    private string $siteDir;

    protected function setUp(): void
    {
        ServiceContainer::reset();
        // Isolate from the real environment, which may set OPENEMR_DB_*.
        OEEnvBag::getInstance()->replace([]);
        $this->siteDir = sys_get_temp_dir() . '/site-install-state-' . uniqid();
        mkdir($this->siteDir);
        OEGlobalsBag::getInstance()->set('OE_SITE_DIR', $this->siteDir);
    }

    protected function tearDown(): void
    {
        ServiceContainer::reset();
        (new ReflectionProperty(OEEnvBag::class, 'instances'))->setValue(null, []);
        if (file_exists($this->siteDir . '/sqlconf.php')) {
            unlink($this->siteDir . '/sqlconf.php');
        }
        rmdir($this->siteDir);
    }

    #[DataProvider('sqlconfProvider')]
    public function testReadsInstallFlagFromSqlconf(string $sqlconf, bool $expected): void
    {
        file_put_contents($this->siteDir . '/sqlconf.php', $sqlconf);

        self::assertSame(
            $expected,
            ServiceContainer::getSiteInstallState()->isInstalled,
            'only $config === 1 means installed',
        );
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sqlconfProvider(): array
    {
        return [
            'installed' => ["<?php\n\$config = 1;\n", true],
            'setup required' => ["<?php\n\$config = 0;\n", false],
            'flag not set' => ["<?php\n", false],
        ];
    }

    public function testMissingSqlconfIsNotInstalled(): void
    {
        self::assertFalse(
            ServiceContainer::getSiteInstallState()->isInstalled,
            'a site without sqlconf.php has not been installed',
        );
    }

    public function testRequiresSiteDir(): void
    {
        OEGlobalsBag::getInstance()->set('OE_SITE_DIR', '');

        $this->expectException(LogicException::class);
        ServiceContainer::getSiteInstallState();
    }

    #[DataProvider('sqlconfProvider')]
    public function testEnvDatabaseConfigIsAlwaysInstalled(string $sqlconf): void
    {
        file_put_contents($this->siteDir . '/sqlconf.php', $sqlconf);
        OEEnvBag::getInstance()->set('OPENEMR_DB_NAME', '');

        self::assertTrue(
            ServiceContainer::getSiteInstallState()->isInstalled,
            'setting OPENEMR_DB_NAME, even to empty, overrides sqlconf.php',
        );
    }

    public function testEnvDatabaseConfigDoesNotNeedSiteDir(): void
    {
        OEGlobalsBag::getInstance()->set('OE_SITE_DIR', '');
        OEEnvBag::getInstance()->set('OPENEMR_DB_NAME', 'openemr');

        self::assertTrue(
            ServiceContainer::getSiteInstallState()->isInstalled,
            'env database config does not consult sqlconf.php',
        );
    }
}
