<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace {
    $openPgpSrc = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-openpgp/src/';
    spl_autoload_register(static function (string $class) use ($openPgpSrc): void {
        $prefix = 'OpenEMR\\Modules\\OpenPgp\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $file = $openPgpSrc . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

namespace OpenEMR\Tests\Isolated\Modules\OpenPgp {

    use OpenEMR\Modules\OpenPgp\Crypto\CryptoBackendDetector;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class CryptoBackendDetectorTest extends TestCase
    {
        public function testForcedAvailabilityFlags(): void
        {
            $this->assertTrue(CryptoBackendDetector::alwaysAvailable()->isAvailable());
            $this->assertFalse(CryptoBackendDetector::neverAvailable()->isAvailable());
            $this->assertStringContainsString(
                'Neither the PECL gnupg',
                CryptoBackendDetector::neverAvailable()->describeAvailability()
            );
        }
    }
}
