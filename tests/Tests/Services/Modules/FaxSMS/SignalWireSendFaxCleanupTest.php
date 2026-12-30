<?php

/**
 * SignalWire sendFax() refuses a bad request before it decrypts anything, so
 * the staged upload survives for a retry. Once it has decrypted the upload,
 * it always removes the decrypted copy, and removes the upload unless the
 * failure left nothing sent to SignalWire.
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
use OpenEMR\Common\Utils\Json;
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
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

final class SignalWireSendFaxCleanupTest extends TestCase
{
    private string $stageDir = '';

    /** A PDF unique to this test, so no other process's temp file matches it. */
    private string $pdf = '';

    /** What stage() last wrote, which the decrypted copy would hold. */
    private string $stagedContent = '';

    /** @var list<string> Outbound media files the send under test named. */
    private array $mediaPaths = [];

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
        $this->pdf = "%PDF-1.4\n" . uniqid('signalwire cleanup test ', true) . "\n%%EOF\n";
        $this->stagedContent = '';
        $this->mediaPaths = [];
    }

    protected function tearDown(): void
    {
        // A send leaves its media for SignalWire to fetch; remove only what this test's send named.
        (new Filesystem())->remove([$this->stageDir, ...$this->mediaPaths]);
        parent::tearDown();
    }

    public function testSuccessfulSendUsesTheRequestHostAndRemovesTheStagedUpload(): void
    {
        $staged = $this->stage($this->pdf);
        $sent = $this->sentRequests();
        $rest = $this->restClient(new Response(201, [], '{"sid":"FX123","status":"queued"}'), $sent);

        $vendor = $this->vendor('https://clinic.example.org/', [
            'file' => $staged,
            'phone' => '5551234567',
            'email' => '',
        ], $rest);

        $this->assertSame('Fax Successfully Sent', $vendor->sendFax());
        $mediaUrl = $this->mediaUrlSentIn($sent);
        $webRoot = OEGlobalsBag::getInstance()->getWebRoot();
        $this->assertStringStartsWith(
            'https://clinic.example.org' . $webRoot . '/interface/modules/custom_modules/oe-module-faxsms/library/faxMedia.php?',
            $mediaUrl
        );
        $this->assertFileDoesNotExist($staged);
        $this->assertDecryptedCopyRemoved();
        // Cleanup must leave the media SignalWire has yet to fetch.
        $this->assertStringEqualsFile($this->mediaPathIn($mediaUrl), $this->pdf);
    }

    public function testFailedSendRemovesTheStagedUploadAndItsPlaintext(): void
    {
        $staged = $this->stage($this->pdf);
        $sent = $this->sentRequests();
        $rest = $this->restClient(new Response(500, [], '{"message":"unavailable"}'), $sent);

        $vendor = $this->vendor('https://clinic.example.org/', [
            'file' => $staged,
            'phone' => '5551234567',
            'email' => '',
        ], $rest);

        $this->assertStringStartsWith('Error: ', $vendor->sendFax());
        $this->mediaPathIn($this->mediaUrlSentIn($sent));
        $this->assertFileDoesNotExist($staged);
        $this->assertDecryptedCopyRemoved();
    }

    public function testFailedMediaPreparationKeepsTheStagedUploadAndRemovesItsPlaintext(): void
    {
        // SignalWire only sends PDFs, so media preparation refuses this.
        $staged = $this->stage(uniqid('plain text, not a PDF ', true) . "\n");

        $vendor = $this->vendor('https://clinic.example.org/', [
            'file' => $staged,
            'phone' => '5551234567',
            'email' => '',
        ]);

        $this->assertSame(
            'Error: Could not prepare the document for faxing - SignalWire requires a valid PDF.',
            $vendor->sendFax()
        );
        // Nothing reached SignalWire, so the dialog can resubmit the same upload.
        $this->assertFileExists($staged);
        $this->assertDecryptedCopyRemoved();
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
        $staged = $this->stage($this->pdf);

        $vendor = $this->vendor($uri, [
            'file' => $staged,
            'phone' => $phone,
            'email' => '',
        ]);

        $this->assertSame($expected, $vendor->sendFax());
        // Nothing was decrypted, and the encrypted upload is still there to retry.
        $this->assertDecryptedCopyRemoved();
        $this->assertFileExists($staged);
    }

    private function stage(string $content): string
    {
        $staged = $this->stageDir . '/letter_0123abcd.pdf';
        file_put_contents($staged, $content);
        $this->stagedContent = $content;
        return $staged;
    }

    /**
     * FaxUploadStaging::decryptStagedToTemp() writes the decrypted copy to a
     * fax_* temp file. No such file may still hold what this test staged.
     */
    private function assertDecryptedCopyRemoved(): void
    {
        $fs = new Filesystem();
        $leftovers = [];
        foreach (glob(sys_get_temp_dir() . '/fax_*') ?: [] as $path) {
            try {
                $content = $fs->readFile($path);
            } catch (IOException) {
                // Another process removed or locked it; it isn't this send's copy.
                continue;
            }
            if ($content === $this->stagedContent) {
                $leftovers[] = $path;
            }
        }
        $this->assertSame([], $leftovers);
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
     * @param \ArrayObject<int, array<array-key, mixed>> $sent
     */
    private function mediaUrlSentIn(\ArrayObject $sent): string
    {
        $this->assertCount(1, $sent);
        $sentRequest = $sent[0]['request'] ?? null;
        $this->assertInstanceOf(RequestInterface::class, $sentRequest);
        parse_str((string) $sentRequest->getBody(), $form);
        $mediaUrl = $form['MediaUrl'] ?? null;
        $this->assertIsString($mediaUrl);
        return $mediaUrl;
    }

    /**
     * The outbound media file a media URL names, recorded for tearDown(). The
     * stubbed crypto leaves the URL's token as the JSON that names it.
     */
    private function mediaPathIn(string $mediaUrl): string
    {
        $token = Json::decode(Request::create($mediaUrl)->query->getString('t'));
        $this->assertIsArray($token);
        $name = $token['f'] ?? null;
        $this->assertIsString($name);
        $path = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR') . '/documents/logs_and_misc/fax_outbound/' . $name;
        $this->mediaPaths[] = $path;
        return $path;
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
     * @param string $uri The request's URL, or '' for a request with no host
     * @param array<string, string> $params The POSTed send parameters
     */
    private function vendor(string $uri, array $params, ?SignalWireRestClient $rest = null): SignalWireClient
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
        // Leave the media token unencrypted, so a test can read the file name in it.
        $crypto->method('encryptStandard')->willReturnArgument(0);

        $request = $uri === '' ? new Request([], $params) : Request::create($uri, 'POST', $params);

        $this->set($vendor, SignalWireClient::class, 'client', $rest ?? $this->createStub(SignalWireRestClient::class));
        $this->set($vendor, SignalWireClient::class, 'crypto', $crypto);
        $this->set($vendor, SignalWireClient::class, 'uploadStaging', new FaxUploadStaging($crypto, new NullLogger()));
        $this->set($vendor, SignalWireClient::class, 'logger', new NullLogger());
        $this->set($vendor, AppDispatch::class, 'request', $request);
        return $vendor;
    }

    /**
     * @param class-string $declaringClass
     */
    private function set(object $object, string $declaringClass, string $property, mixed $value): void
    {
        (new ReflectionProperty($declaringClass, $property))->setValue($object, $value);
    }
}
