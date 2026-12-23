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
    require_once __DIR__ . '/OpenPgpTestAutoload.php';
}

namespace OpenEMR\Tests\Isolated\Modules\OpenPgp {

    use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class TransferDisabledTest extends TestCase
    {
        public function testTransferEntryPointGuardsWhenSettingOff(): void
        {
            $settings = OpenPgpModuleSettings::fromArray([]);
            $this->assertFalse($settings->isTransferEnabled());

            $path = dirname(__DIR__, 5)
                . '/interface/modules/custom_modules/oe-module-openpgp/public/transfer.php';
            $this->assertFileExists($path);
            $src = file_get_contents($path);
            self::assertIsString($src);
            $this->assertStringContainsString('isTransferEnabled', $src);
            $this->assertStringContainsString('HTTP_NOT_FOUND', $src);
            $this->assertStringContainsString('Not Found', $src);
        }
    }
}
