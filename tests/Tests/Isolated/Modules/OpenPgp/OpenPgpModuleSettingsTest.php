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

    use OpenEMR\Modules\OpenPgp\Settings\OpenPgpModuleSettings;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class OpenPgpModuleSettingsTest extends TestCase
    {
        public function testBlockPlainEmailCannotEnableWhileEmailEncryptOff(): void
        {
            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::BLOCK_PLAIN_EMAIL => '1',
                OpenPgpModuleSettings::EMAIL_ENCRYPT => '',
            ]);

            $this->assertFalse($settings->canEnableBlockPlainEmail());
            $this->assertFalse($settings->isBlockPlainEmailEnabled());
            $this->assertFalse($settings->isEmailEncryptEnabled());
        }

        public function testBlockPlainEmailEnabledOnlyWithEmailEncryptOn(): void
        {
            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::BLOCK_PLAIN_EMAIL => '1',
                OpenPgpModuleSettings::EMAIL_ENCRYPT => '1',
            ]);

            $this->assertTrue($settings->canEnableBlockPlainEmail());
            $this->assertTrue($settings->isBlockPlainEmailEnabled());
        }

        public function testFeaturesDisallowedWithoutCryptoBackend(): void
        {
            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::SIGN_DOCUMENTS => '1',
            ]);

            $this->assertFalse($settings->featuresAllowed(false));
            $this->assertFalse($settings->isSignDocumentsEffectivelyEnabled(false));
            $this->assertTrue($settings->isSignDocumentsEffectivelyEnabled(true));
        }

        public function testUnimplementedKeyModesResolveToServer(): void
        {
            $settings = OpenPgpModuleSettings::fromArray([
                OpenPgpModuleSettings::KEY_MODE => 'hybrid',
            ]);
            $this->assertSame('server', $settings->getKeyMode());
        }
    }
}
