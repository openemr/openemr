<?php

/**
 * etherFax send results: a file the client cannot send reports an error, and
 * forwarding a fax accepts only the results that mean it was sent.
 *
 * forwardFax() used to treat a FaxResult of 0 (Success) as a failure, and
 * etherFaxSend() left FaxResult at 0 when it refused an empty file, so
 * sendFax() reported that unsent fax as a success.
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
use Doctrine\DBAL\Exception as DBALException;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Controller\EtherFaxActions;
use OpenEMR\Modules\FaxSMS\EtherFax\EtherFaxClient;
use OpenEMR\Modules\FaxSMS\EtherFax\FaxResult;
use OpenEMR\Modules\FaxSMS\EtherFax\FaxStatus;
use OpenEMR\Modules\FaxSMS\Service\FaxUploadStaging;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

final class EtherFaxSendResultTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-faxsms';

    private const JOB_ID = 'a1b2c3d4-0000-4000-8000-000000000017';

    private const CONTENT = "%PDF-1.4\netherFax send result test\n%%EOF\n";

    // forwardFax() starts every reply with this line, then each recipient's outcome.
    private const FORWARD_HEADER = 'Forwarding Requests<br />';

    private string $root = '';

    private mixed $faxEnabled = null;

    /**
     * @codeCoverageIgnore PHPUnit runs setUpBeforeClass before coverage instrumentation starts.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = reset($loaders);
        if (!$loader instanceof ClassLoader) {
            // @codeCoverageIgnoreStart
            // Defensive — PHPUnit always runs under Composer's autoloader, so
            // there is always a registered ClassLoader in CI.
            self::fail('Composer ClassLoader not available to register module autoload prefix.');
            // @codeCoverageIgnoreEnd
        }
        $loader->addPsr4('OpenEMR\\Modules\\FaxSMS\\', dirname(__DIR__, 5) . self::MODULE_DIR . '/src/');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/etherfax-send-result-' . bin2hex(random_bytes(4));
        (new Filesystem())->mkdir($this->root, 0700);
        $globals = OEGlobalsBag::getInstance();
        $this->faxEnabled = $globals->get('oefax_enable_fax');
        $globals->set('oefax_enable_fax', 1);
    }

    protected function tearDown(): void
    {
        OEGlobalsBag::getInstance()->set('oefax_enable_fax', $this->faxEnabled);
        (new Filesystem())->remove($this->root);
        parent::tearDown();
    }

    public function testAnEmptyFileReportsAnInvalidFile(): void
    {
        $file = $this->root . '/empty.pdf';
        (new Filesystem())->touch($file);

        $status = (new EtherFaxClient())->etherFaxSend('+15551234567', $file, null);

        $this->assertSame(FaxResult::INVALID_OR_MISSING_FILE->value, $status->FaxResult);
        $this->assertSame(FaxResult::INVALID_OR_MISSING_FILE->value, $status->Result);
    }

    #[DataProvider('sentResultProvider')]
    public function testForwardReportsASentFax(int $faxResult): void
    {
        $sent = $this->faxStatus($faxResult);
        $client = $this->createMock(EtherFaxClient::class);
        $client->expects($this->once())->method('etherFaxSend')->willReturn($sent);
        // forwardFax() polls an InProgress send until it leaves InProgress.
        $client->method('getFaxStatus')->willReturn($this->faxStatus(0));

        $result = $this->forwarder($client)->forwardFax();

        $this->assertStringContainsString('Successfully forwarded fax to', $result);
        $this->assertStringNotContainsString('Error', $result);
    }

    /**
     * @return array<string, array{int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sentResultProvider(): array
    {
        return [
            'success' => [0],
            'in progress' => [2],
        ];
    }

    #[DataProvider('failedResultProvider')]
    public function testForwardReportsAFailedSend(int $faxResult, string $label): void
    {
        $failed = $this->faxStatus($faxResult);
        $failed->Result = $faxResult;
        $failed->Message = 'refused';
        $client = $this->createMock(EtherFaxClient::class);
        $client->expects($this->once())->method('etherFaxSend')->willReturn($failed);
        $client->expects($this->never())->method('getFaxStatus');

        $this->assertSame(
            js_escape(self::FORWARD_HEADER . 'Error: ' . trim('refused ' . $label)),
            $this->forwarder($client)->forwardFax()
        );
    }

    /**
     * @return array<string, array{int, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function failedResultProvider(): array
    {
        return [
            'error' => [1, 'Error'],
            'line busy' => [3, 'LineBusy'],
            'invalid file' => [9, 'InvalidOrMissingFile'],
            'unknown code' => [26, ''],
        ];
    }

    public function testForwardEscapesTheEtherFaxMessage(): void
    {
        $failed = $this->faxStatus(3);
        $failed->Message = '<img src=x onerror=alert(1)>';
        $client = $this->createMock(EtherFaxClient::class);
        $client->method('etherFaxSend')->willReturn($failed);

        $this->assertSame(
            js_escape(self::FORWARD_HEADER . 'Error: &lt;img src=x onerror=alert(1)&gt; LineBusy'),
            $this->forwarder($client)->forwardFax()
        );
    }

    public function testForwardReportsAFailureFoundByPolling(): void
    {
        $accepted = $this->faxStatus(2);
        $accepted->Message = 'accepted';
        $busy = $this->faxStatus(3);
        $busy->Message = 'remote busy';
        $client = $this->createMock(EtherFaxClient::class);
        $client->method('etherFaxSend')->willReturn($accepted);
        $client->expects($this->exactly(2))->method('getFaxStatus')
            ->willReturnOnConsecutiveCalls($this->faxStatus(2), $busy);

        $this->assertSame(
            js_escape(self::FORWARD_HEADER . 'Error: remote busy LineBusy'),
            $this->forwarder($client)->forwardFax()
        );
    }

    public function testForwardStopsPollingAnUnreadableStatus(): void
    {
        $client = $this->createMock(EtherFaxClient::class);
        $client->method('etherFaxSend')->willReturn($this->faxStatus(2));
        $client->expects($this->once())->method('getFaxStatus')->willReturn(null);

        $this->assertStringContainsString('Fax forward is still in progress to', $this->forwarder($client)->forwardFax());
    }

    public function testForwardKeepsTheStatusLinesWhenTheSendThrows(): void
    {
        $client = $this->createMock(EtherFaxClient::class);
        $client->method('etherFaxSend')->willThrowException(new \RuntimeException('connection reset'));

        $this->assertSame(
            js_escape(self::FORWARD_HEADER . 'Error: fax operation failed'),
            $this->forwarder($client)->forwardFax()
        );
    }

    public function testForwardStopsPollingAFaxStillInProgress(): void
    {
        $client = $this->createMock(EtherFaxClient::class);
        $client->method('etherFaxSend')->willReturn($this->faxStatus(2));
        $client->expects($this->exactly(3))->method('getFaxStatus')->willReturn($this->faxStatus(2));

        $result = $this->forwarder($client)->forwardFax();

        $this->assertStringContainsString('Fax forward is still in progress to', $result);
        $this->assertStringNotContainsString('Error', $result);
    }

    public function testForwardRecordsAFaxStillInProgressInTheSentList(): void
    {
        $accepted = $this->faxStatus(2);
        $accepted->FaxImage = 'image';
        $client = $this->createMock(EtherFaxClient::class);
        $client->method('etherFaxSend')->willReturn($accepted);
        // The status responses carry no image, so the recorded fax keeps the submitted one.
        $client->method('getFaxStatus')->willReturnCallback(fn(): FaxStatus => $this->faxStatus(2));
        $forwarder = $this->forwarder($client);
        $forwarder->expects($this->once())->method('insertSentFaxQueue')->with(
            $this->callback(fn(FaxStatus $status): bool => $status->JobId === self::JOB_ID
                && $status->FaxResult === 2
                && $status->FaxImage === 'image'),
            $this->anything(),
            $this->anything(),
            'Forwarded',
            'referral.pdf',
            'application/pdf'
        );

        $forwarder->forwardFax();
    }

    public function testForwardRecordsTheFinishingStatusWithTheSubmittedImage(): void
    {
        $accepted = $this->faxStatus(2);
        $accepted->FaxImage = 'image';
        $client = $this->createMock(EtherFaxClient::class);
        $client->method('etherFaxSend')->willReturn($accepted);
        $client->method('getFaxStatus')->willReturn($this->faxStatus(0));
        $forwarder = $this->forwarder($client);
        $forwarder->expects($this->once())->method('insertSentFaxQueue')->with(
            $this->callback(fn(FaxStatus $status): bool => $status !== $accepted
                && $status->FaxResult === 0
                && $status->FaxImage === 'image'),
        );

        $this->assertStringContainsString('Successfully forwarded fax to', $forwarder->forwardFax());
    }

    #[DataProvider('mimeTypeProvider')]
    public function testForwardRecordsTheFaxMediaType(string $sourceType, string $recordedType): void
    {
        $client = $this->createMock(EtherFaxClient::class);
        $client->method('etherFaxSend')->willReturn($this->faxStatus(0));
        $forwarder = $this->forwarder($client, $sourceType);
        $forwarder->expects($this->once())->method('insertSentFaxQueue')->with(
            $this->anything(),
            $this->anything(),
            $this->anything(),
            $this->anything(),
            $this->anything(),
            $recordedType
        );

        $forwarder->forwardFax();
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function mimeTypeProvider(): array
    {
        return [
            'tiff' => ['image/tiff', 'image/tiff'],
            'pdf with a parameter' => ['Application/PDF; charset=binary', 'application/pdf'],
            'tiff with a parameter' => ['image/tiff; name=fax.tif', 'image/tiff'],
        ];
    }

    #[DataProvider('recordingFailureProvider')]
    public function testForwardStillReportsTheSendWhenRecordingFails(\Throwable $failure): void
    {
        $client = $this->createMock(EtherFaxClient::class);
        $client->method('etherFaxSend')->willReturn($this->faxStatus(0));
        $forwarder = $this->forwarder($client);
        $forwarder->method('insertSentFaxQueue')->willThrowException($failure);

        $result = $forwarder->forwardFax();

        $this->assertStringContainsString('Successfully forwarded fax to', $result);
        $this->assertStringNotContainsString('Error', $result);
    }

    /**
     * @return array<string, array{\Throwable}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function recordingFailureProvider(): array
    {
        return [
            'sent-list insert' => [new SqlQueryException('INSERT', 'database gone')],
            // With SQL auditing on, the audit row is written through DBAL inside the insert.
            'audit write' => [new class ('audit connection gone') extends \RuntimeException implements DBALException {
            }],
        ];
    }

    public function testForwardRecordsAFailedFaxInTheSentList(): void
    {
        $busy = $this->faxStatus(3);
        $client = $this->createMock(EtherFaxClient::class);
        $client->method('etherFaxSend')->willReturn($busy);
        $forwarder = $this->forwarder($client);
        $forwarder->expects($this->once())->method('insertSentFaxQueue')->with($busy);

        $forwarder->forwardFax();
    }

    public function testForwardRecordsNothingWithoutAJobId(): void
    {
        $refused = $this->faxStatus(9);
        $refused->JobId = null;
        $client = $this->createMock(EtherFaxClient::class);
        $client->method('etherFaxSend')->willReturn($refused);
        $forwarder = $this->forwarder($client);
        $forwarder->expects($this->never())->method('insertSentFaxQueue');

        $forwarder->forwardFax();
    }

    private function faxStatus(int $faxResult): FaxStatus
    {
        $status = new FaxStatus();
        $status->FaxResult = $faxResult;
        $status->JobId = self::JOB_ID;
        return $status;
    }

    /**
     * An EtherFaxActions that forwards a queued PDF to a fax number through
     * the client given.
     */
    private function forwarder(EtherFaxClient $client, string $mimeType = 'application/pdf'): EtherFaxActions&MockObject
    {
        $queued = new \stdClass();
        $queued->FaxImage = base64_encode(self::CONTENT);
        $queued->DocumentParams = new \stdClass();
        $queued->DocumentParams->Type = $mimeType;
        $queued->DocumentParams->Name = 'referral.pdf';

        $actions = $this->getMockBuilder(EtherFaxActions::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authenticate', 'fetchFaxFromQueue', 'pauseBeforePoll', 'insertSentFaxQueue'])
            ->getMock();
        $actions->method('authenticate')->willReturn(1);
        $actions->method('fetchFaxFromQueue')->willReturn($queued);
        (new \ReflectionProperty(AppDispatch::class, 'request'))->setValue($actions, Request::create('/', 'POST', [
            'docid' => self::JOB_ID,
            'phone' => '5551234567',
            'email' => '',
        ]));
        // Set the properties the disabled constructor would have.
        $properties = [
            'client' => $client,
            'uploadStaging' => FaxUploadStaging::create(),
            'baseDir' => $this->root,
            'credentials' => ['phone' => '5550001111'],
        ];
        foreach ($properties as $name => $value) {
            (new \ReflectionProperty(EtherFaxActions::class, $name))->setValue($actions, $value);
        }
        return $actions;
    }
}
