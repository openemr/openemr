<?php

/**
 * SignalWire sendFax() refuses a bad request before it decrypts anything, so
 * the staged upload survives for a retry. Once it has decrypted the upload,
 * it removes the upload and its decrypted copy whether the send succeeds or
 * fails.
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
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Controller\SignalWireClient;
use OpenEMR\Modules\FaxSMS\RestClient\SignalWire\Rest\Client as SignalWireRestClient;
use OpenEMR\Modules\FaxSMS\Service\FaxUploadStaging;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

final class SignalWireSendFaxCleanupTest extends TestCase
{
    private const CONTENT = "%PDF-1.4\nsignalwire cleanup test\n%%EOF\n";

    private string $stageDir = '';

    /** @var list<string> Outbound media files present before the test. */
    private array $outboundBefore = [];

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
        $this->outboundBefore = $this->outboundMediaFiles();
    }

    protected function tearDown(): void
    {
        // A send leaves its media for SignalWire to fetch; remove what this test staged.
        (new Filesystem())->remove([
            $this->stageDir,
            ...array_diff($this->outboundMediaFiles(), $this->outboundBefore),
        ]);
        parent::tearDown();
    }

    public function testSuccessfulSendUsesTheRequestHostAndRemovesTheStagedUpload(): void
    {
        $staged = $this->stage(self::CONTENT);
        $plaintextBefore = $this->plaintextTempFiles();
        $sent = $this->sentRequests();
        $rest = $this->restClient(new Response(201, [], '{"sid":"FX123","status":"queued"}'), $sent);

        $vendor = $this->vendor(Request::create('https://clinic.example.org/'), [
            'file' => $staged,
            'phone' => '5551234567',
            'email' => '',
        ], $rest);

        $this->assertSame('Fax Successfully Sent', $vendor->sendFax());
        $this->assertCount(1, $sent);
        $sentRequest = $sent[0]['request'] ?? null;
        $this->assertInstanceOf(RequestInterface::class, $sentRequest);
        parse_str((string) $sentRequest->getBody(), $form);
        $mediaUrl = $form['MediaUrl'] ?? null;
        $this->assertIsString($mediaUrl);
        $webRoot = OEGlobalsBag::getInstance()->getWebRoot();
        $this->assertStringStartsWith(
            'https://clinic.example.org' . $webRoot . '/interface/modules/custom_modules/oe-module-faxsms/library/faxMedia.php?',
            $mediaUrl
        );
        $this->assertFileDoesNotExist($staged);
        $this->assertSame([], array_values(array_diff($this->plaintextTempFiles(), $plaintextBefore)));
        // Cleanup must leave the media SignalWire has yet to fetch.
        $outbound = array_values(array_diff($this->outboundMediaFiles(), $this->outboundBefore));
        $this->assertCount(1, $outbound);
        $this->assertStringEqualsFile($outbound[0], self::CONTENT);
    }

    public function testFailedSendRemovesTheStagedUploadAndItsPlaintext(): void
    {
        $staged = $this->stage(self::CONTENT);
        $plaintextBefore = $this->plaintextTempFiles();
        $sent = $this->sentRequests();
        $rest = $this->restClient(new Response(500, [], '{"message":"unavailable"}'), $sent);

        $vendor = $this->vendor(Request::create('https://clinic.example.org/'), [
            'file' => $staged,
            'phone' => '5551234567',
            'email' => '',
        ], $rest);

        $this->assertStringStartsWith('Error: ', $vendor->sendFax());
        $this->assertCount(1, $sent);
        $this->assertFileDoesNotExist($staged);
        $this->assertSame([], array_values(array_diff($this->plaintextTempFiles(), $plaintextBefore)));
    }

    public function testFailedMediaPreparationRemovesTheStagedUploadAndItsPlaintext(): void
    {
        // SignalWire only sends PDFs, so media preparation refuses this.
        $staged = $this->stage("plain text, not a PDF\n");
        $plaintextBefore = $this->plaintextTempFiles();

        $vendor = $this->vendor(Request::create('https://clinic.example.org/'), [
            'file' => $staged,
            'phone' => '5551234567',
            'email' => '',
        ]);

        $this->assertSame(
            'Error: Could not prepare the document for faxing - SignalWire requires a valid PDF.',
            $vendor->sendFax()
        );
        $this->assertFileDoesNotExist($staged);
        $this->assertSame([], array_values(array_diff($this->plaintextTempFiles(), $plaintextBefore)));
    }

    /**
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function refusedBeforeDecryptingProvider(): array
    {
        return [
            // A background task builds its request from an empty $_SERVER.
            'no request host' => ['', '5551234567', 'Error: SignalWire faxes can only be sent from a web request.'],
            // The dialog requires a phone, but not one that parses.
            'phone number that does not parse' => [
                'https://clinic.example.org/',
                'not a number',
                'Error: Invalid phone number',
            ],
        ];
    }

    #[DataProvider('refusedBeforeDecryptingProvider')]
    public function testRefusalBeforeDecryptingKeepsTheStagedUpload(string $uri, string $phone, string $expected): void
    {
        $staged = $this->stage(self::CONTENT);
        $plaintextBefore = $this->plaintextTempFiles();

        $vendor = $this->vendor($uri === '' ? new Request() : Request::create($uri), [
            'file' => $staged,
            'phone' => $phone,
            'email' => '',
        ]);

        $this->assertSame($expected, $vendor->sendFax());
        // Nothing was decrypted, and the encrypted upload is still there to retry.
        $this->assertSame([], array_values(array_diff($this->plaintextTempFiles(), $plaintextBefore)));
        $this->assertFileExists($staged);
    }

    private function stage(string $content): string
    {
        $staged = $this->stageDir . '/letter_0123abcd.pdf';
        file_put_contents($staged, $content);
        return $staged;
    }

    /**
     * A container for Guzzle's history middleware to record requests in.
     *
     * @return \ArrayObject<int, array<array-key, mixed>>
     */
    private function sentRequests(): \ArrayObject
    {
        return new \ArrayObject();
    }

    /**
     * A SignalWire REST client whose HTTP layer answers with $response and
     * records each request it was sent in $sent.
     *
     * @param \ArrayObject<int, array<array-key, mixed>> $sent
     */
    private function restClient(Response $response, \ArrayObject $sent): SignalWireRestClient
    {
        $stack = HandlerStack::create(new MockHandler([$response]));
        $stack->push(Middleware::history($sent));
        return new SignalWireRestClient('project', 'token', [
            'signalwireSpaceUrl' => 'example.signalwire.com',
            'httpClient' => new GuzzleClient(['handler' => $stack]),
        ]);
    }

    /**
     * @param array<string, string> $request
     */
    private function vendor(Request $httpRequest, array $request, ?SignalWireRestClient $rest = null): SignalWireClient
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
        // The media URL carries an encrypted token; its value doesn't matter here.
        $crypto->method('encryptStandard')->willReturn('media-token');

        $this->set($vendor, SignalWireClient::class, 'client', $rest ?? $this->createStub(SignalWireRestClient::class));
        $this->set($vendor, SignalWireClient::class, 'crypto', $crypto);
        $this->set($vendor, SignalWireClient::class, 'uploadStaging', new FaxUploadStaging($crypto, new NullLogger()));
        $this->set($vendor, SignalWireClient::class, 'request', $httpRequest);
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

    /**
     * The media files uploadFileForFax() stages for SignalWire to fetch.
     *
     * @return list<string>
     */
    private function outboundMediaFiles(): array
    {
        $siteDir = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        $files = glob($siteDir . '/documents/logs_and_misc/fax_outbound/fax_out_*.pdf');
        return $files === false ? [] : $files;
    }
}
