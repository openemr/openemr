<?php

/**
 * SignalWire sendFax() removes the staged upload and its decrypted copy when
 * it returns before the fax goes out.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\FaxSMS;

use Composer\Autoload\ClassLoader;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Controller\SignalWireClient;
use OpenEMR\Modules\FaxSMS\RestClient\SignalWire\Rest\Client as SignalWireRestClient;
use OpenEMR\Modules\FaxSMS\Service\FaxUploadStaging;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

final class SignalWireSendFaxCleanupTest extends TestCase
{
    private const CONTENT = "%PDF-1.4\nsignalwire cleanup test\n%%EOF\n";

    private string $stageDir = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
        }
        $loader->addPsr4(
            'OpenEMR\\Modules\\FaxSMS\\',
            dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-faxsms/src/'
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->stageDir = sys_get_temp_dir() . '/' . uniqid('signalwire-cleanup-', true);
        (new Filesystem())->mkdir($this->stageDir, 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->stageDir);
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function earlyReturnProvider(): array
    {
        return [
            'no phone number' => ['', 'Error: Invalid phone number'],
            // A request with no host (as under cron) can't build the media URL.
            'no request host' => [
                '5551234567',
                'Error: Could not prepare the document for faxing - SignalWire requires a valid PDF.',
            ],
        ];
    }

    #[DataProvider('earlyReturnProvider')]
    public function testEarlyReturnRemovesTheStagedUploadAndItsPlaintext(string $phone, string $expected): void
    {
        $staged = $this->stageDir . '/letter_0123abcd.pdf';
        file_put_contents($staged, self::CONTENT);
        $plaintextBefore = $this->plaintextTempFiles();

        $vendor = $this->vendor([
            'file' => $staged,
            'phone' => $phone,
            'email' => '',
        ]);

        $this->assertSame($expected, $vendor->sendFax());
        $this->assertFileDoesNotExist($staged);
        $this->assertSame([], array_values(array_diff($this->plaintextTempFiles(), $plaintextBefore)));
    }

    /**
     * @param array<string, string> $request
     */
    private function vendor(array $request): SignalWireClient
    {
        // The constructor loads credentials and dispatches the request, so
        // skip it and set only what sendFax() reads before the SDK call.
        $vendor = $this->getMockBuilder(SignalWireClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authenticate'])
            ->getMock();
        $vendor->method('authenticate')->willReturn(1);

        // Staged files here are plaintext, so decryption passes bytes through.
        $crypto = $this->createStub(CryptoInterface::class);
        $crypto->method('decryptFromFilesystem')->willReturnArgument(0);

        $this->set($vendor, SignalWireClient::class, 'client', $this->createStub(SignalWireRestClient::class));
        $this->set($vendor, SignalWireClient::class, 'uploadStaging', new FaxUploadStaging($crypto, new NullLogger()));
        $this->set($vendor, SignalWireClient::class, 'request', new Request());
        $this->set($vendor, SignalWireClient::class, 'logger', new NullLogger());
        $this->set($vendor, AppDispatch::class, '_request', $request);
        return $vendor;
    }

    /**
     * @param class-string $declaringClass
     */
    private function set(object $object, string $declaringClass, string $property, mixed $value): void
    {
        (new ReflectionProperty($declaringClass, $property))->setValue($object, $value);
    }

    /**
     * The decrypted copies FaxUploadStaging::decryptStagedToTemp() writes.
     *
     * @return list<string>
     */
    private function plaintextTempFiles(): array
    {
        $files = glob(sys_get_temp_dir() . '/fax_*');
        return $files === false ? [] : $files;
    }
}
