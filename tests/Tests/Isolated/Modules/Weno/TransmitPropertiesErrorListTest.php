<?php

/**
 * TransmitProperties::buildErrorList() sorts the REQED, WARNS and INFO messages
 * the getters return into the errors, warnings and info shown before an eRx is
 * sent.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace {
    $wenoModuleSrc = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-weno/src/';
    if (!is_dir($wenoModuleSrc)) {
        throw new RuntimeException(
            'Weno module source not found at ' . $wenoModuleSrc
            . ' - this test moved and the relative path needs updating.'
        );
    }
    spl_autoload_register(static function (string $class) use ($wenoModuleSrc): void {
        $prefix = 'OpenEMR\\Modules\\WenoModule\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $file = $wenoModuleSrc . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

namespace OpenEMR\Tests\Isolated\Modules\Weno {

    use OpenEMR\Modules\WenoModule\Services\TransmitProperties;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\Attributes\Test;
    use PHPUnit\Framework\TestCase;

    #[Group('isolated')]
    final class TransmitPropertiesErrorListTest extends TestCase
    {
        private const ICON_END = " event)' role='button' class='fas fa-pen text-warning mx-1'></i>";

        private static function line(string $action, string $message): string
        {
            return "<i onclick='renderDialog(&quot;{$action}&quot;, 7," . self::ICON_END . $message . '<br>';
        }

        #[Test]
        public function sortsMessagesByMarkerAndStripsTheActionTag(): void
        {
            $result = TransmitProperties::buildErrorList([
                ['fname' => 'Ann', 'lname' => 'REQED:{demographics}Last Name Missing'],
                'WARNS:{user_settings}Check email',
                'INFO:{weno_manage}Facility note',
            ], 7);

            $this->assertSame(self::line('demographics', 'REQED:Last Name Missing'), $result['errors']);
            $this->assertSame(self::line('user_settings', 'WARNS:Check email'), $result['warnings']);
            $this->assertSame(self::line('weno_manage', 'INFO:Facility note'), $result['info']);
            $this->assertSame($result['errors'] . $result['warnings'] . $result['info'], $result['string']);
        }

        #[Test]
        public function listsARepeatedMessageOnce(): void
        {
            // getPharmacy() fills two of the values, so its messages arrive twice.
            $pharmacy = ['ncpdp' => 'REQED:{pharmacy}Pharmacy Missing'];

            $result = TransmitProperties::buildErrorList([$pharmacy, $pharmacy], 7);

            $this->assertSame(self::line('pharmacy', 'REQED:Pharmacy Missing'), $result['errors']);
        }

        #[Test]
        public function skipsValuesWithoutAMarker(): void
        {
            $result = TransmitProperties::buildErrorList([
                null,
                '',
                '0',
                42,
                new \stdClass(),
                ['street' => '1 Main St', 'nested' => ['REQED:{demographics}ignored']],
                'plain text',
            ], 7);

            $this->assertSame(['errors' => '', 'warnings' => '', 'info' => '', 'string' => ''], $result);
        }

        #[Test]
        public function quotesAStringUserId(): void
        {
            $result = TransmitProperties::buildErrorList(['REQED:{demographics}Name Missing'], '7');

            $this->assertSame(
                "<i onclick='renderDialog(&quot;demographics&quot;, &quot;7&quot;," . self::ICON_END . 'REQED:Name Missing<br>',
                $result['errors'],
            );
        }

        #[Test]
        public function escapesTheMessageText(): void
        {
            $result = TransmitProperties::buildErrorList(['REQED:{demographics}Name <b>'], 7);

            $this->assertSame(self::line('demographics', 'REQED:Name &lt;b&gt;'), $result['errors']);
        }
    }
}
