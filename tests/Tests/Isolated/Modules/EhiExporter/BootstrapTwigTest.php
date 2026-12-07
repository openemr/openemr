<?php

/**
 * The EHI exporter Bootstrap serves the one Twig environment it builds.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\EhiExporter;

use Composer\Autoload\ClassLoader;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Core\Kernel;
use OpenEMR\Modules\EhiExporter\Bootstrap;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class BootstrapTwigTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4(
            'OpenEMR\\Modules\\EhiExporter\\',
            dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-ehi-exporter/src/'
        );
    }

    protected function setUp(): void
    {
        // GlobalConfig asks the container for crypto, which needs a database.
        ServiceContainer::override(CryptoInterface::class, self::createStub(CryptoInterface::class));
    }

    protected function tearDown(): void
    {
        ServiceContainer::reset();
    }

    public function testGetTwigReturnsTheEnvironmentBuiltForTheModuleTemplates(): void
    {
        $bootstrap = new Bootstrap(
            new EventDispatcher(),
            new Kernel(dirname(__DIR__, 5), ''),
            new NullLogger(),
        );

        $twig = $bootstrap->getTwig();

        $this->assertSame($twig, $bootstrap->getTwig());
        $this->assertTrue($twig->getLoader()->exists('oe-module-ehi-exporter/ehi-exporter.html.twig'));
    }
}
