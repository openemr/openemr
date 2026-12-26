<?php

/**
 * The fax viewFax/forwardFax actions use the posted docid only when it is a
 * fax id, never as part of a provider API path or a file path.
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
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Modules\FaxSMS\Controller\AppDispatch;
use OpenEMR\Modules\FaxSMS\Controller\EtherFaxActions;
use OpenEMR\Modules\FaxSMS\Controller\RCFaxClient;
use OpenEMR\Services\Utils\SQLUpgradeService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RingCentral\SDK\Http\ApiResponse;
use RingCentral\SDK\Platform\Platform;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

final class FaxViewDocIdTest extends TestCase
{
    private const MODULE_DIR = '/interface/modules/custom_modules/oe-module-faxsms';

    /** Marks the queue fixture rows, so cleanup removes only those. */
    private const ACCOUNT = 'fax-view-docid-test';

    /** An etherFax job id is a GUID. */
    private const JOB_ID = 'a1b2c3d4-0000-4000-8000-000000000001';

    private string $root = '';

    private string $store = '';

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
        $loader->addPsr4('OpenEMR\\Modules\\FaxSMS\\', self::repoRoot() . self::MODULE_DIR . '/src/');

        // The module's tables exist only where it is installed; table.sql is
        // what installing runs, and every statement in it is guarded.
        if (!QueryUtils::existsTable('oe_faxsms_queue')) {
            $install = new SQLUpgradeService();
            $install->setRenderOutputToScreen(false);
            $install->setThrowExceptionOnError(true);
            $install->upgradeFromSqlFile('table.sql', self::repoRoot() . self::MODULE_DIR);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/fax-view-docid-' . bin2hex(random_bytes(4));
        $this->store = $this->root . '/store';
        // A directory named "Fax_.." lets a docid that starts with "../"
        // climb out of the store, as one left by an earlier request would.
        (new Filesystem())->mkdir($this->store . '/Fax_..', 0700);
        $this->deleteQueueRows();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
        $this->deleteQueueRows();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notFaxIds(): iterable
    {
        yield 'empty' => [''];
        yield 'parent directories' => ['../../../escaped'];
        yield 'another API path' => ['1/../../../../restapi/v1.0/account/~'];
        yield 'query string' => ['1?view=simple'];
    }

    #[DataProvider('notFaxIds')]
    public function testRingCentralViewFaxRejectsADocIdThatIsNotAMessageId(string $docId): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->never())->method('get');
        $platform->expects($this->never())->method('delete');
        $client = $this->ringCentral(['docid' => $docId, 'delete' => 'true'], $platform);

        $this->assertSame(['error' => 'Error: Invalid fax ID.'], Json::decode($client->viewFax()));
    }

    #[DataProvider('notFaxIds')]
    public function testRingCentralForwardFaxRejectsADocIdThatIsNotAMessageId(string $docId): void
    {
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->never())->method('get');
        $client = $this->ringCentral(['docid' => $docId, 'email' => 'fax@example.com'], $platform);

        $this->assertSame(js_escape('Error: Invalid fax ID.'), $client->forwardFax());
    }

    public function testRingCentralViewFaxLooksUpAMessageId(): void
    {
        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getStatusCode')->willReturn(404);
        $httpResponse->method('getReasonPhrase')->willReturn('Not Found');
        $apiResponse = $this->createMock(ApiResponse::class);
        $apiResponse->method('response')->willReturn($httpResponse);
        $platform = $this->createMock(Platform::class);
        $platform->expects($this->once())
            ->method('get')
            ->with('/account/~/extension/~/message-store/1234567890')
            ->willReturn($apiResponse);
        $client = $this->ringCentral(['docid' => '1234567890'], $platform);

        $this->assertSame(['error' => 'Error: Retrieving Fax: Not Found'], Json::decode($client->viewFax()));
    }

    public function testEtherFaxViewFaxWritesNothingOutsideTheFaxStore(): void
    {
        $result = $this->etherFax(['docid' => '../../../escaped', 'download' => 'true'])->viewFax();

        $this->assertFileDoesNotExist($this->root . '/escaped.txt');
        $this->assertSame(['error' => 'Fax not found'], Json::decode($result));
    }

    public function testEtherFaxViewFaxReportsAFaxThatIsNotQueued(): void
    {
        $result = $this->etherFax(['docid' => 'no-such-job', 'download' => 'true'])->viewFax();

        $this->assertFileDoesNotExist($this->store . '/Fax_no-such-job.txt');
        $this->assertSame(['error' => 'Fax not found'], Json::decode($result));
    }

    public function testEtherFaxViewFaxShowsAQueuedFax(): void
    {
        $image = base64_encode('fax body');
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO `oe_faxsms_queue` (
                `account`, `job_id`, `receive_date`, `deleted`, `details_json`
            )
            VALUES (?, ?, NOW(), 0, ?)
            SQL,
            [
                self::ACCOUNT,
                self::JOB_ID,
                Json::encode(['JobId' => self::JOB_ID, 'FaxImage' => $image, 'DocumentParams' => ['Type' => 'text/plain']]),
            ]
        );

        $result = $this->etherFax(['docid' => self::JOB_ID])->viewFax();

        $this->assertSame(['base64' => $image, 'mime' => 'text/plain'], Json::decode($result));
    }

    /**
     * A RingCentral client whose session is already authenticated.
     *
     * @param array<string, string> $post
     */
    private function ringCentral(array $post, Platform $platform): RCFaxClient
    {
        $client = $this->getMockBuilder(RCFaxClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authenticate'])
            ->getMock();
        $client->method('authenticate')->willReturn(1);
        $client->credentials = ['phone' => '+12024561414'];
        $client->baseDir = $this->store;
        (new \ReflectionProperty(AppDispatch::class, 'request'))->setValue($client, Request::create('/', 'POST', $post));
        (new \ReflectionProperty(RCFaxClient::class, 'platform'))->setValue($client, $platform);
        (new \ReflectionProperty(RCFaxClient::class, 'crypto'))->setValue($client, $this->passThroughCrypto());
        return $client;
    }

    /**
     * An etherFax client whose account is already authenticated.
     *
     * @param array<string, string> $request
     */
    private function etherFax(array $request): EtherFaxActions
    {
        $actions = $this->getMockBuilder(EtherFaxActions::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authenticate'])
            ->getMock();
        $actions->method('authenticate')->willReturn(1);
        (new \ReflectionProperty(AppDispatch::class, 'request'))->setValue($actions, Request::create('/', 'POST', $request));
        (new \ReflectionProperty(EtherFaxActions::class, 'baseDir'))->setValue($actions, $this->store);
        (new \ReflectionProperty(EtherFaxActions::class, 'crypto'))->setValue($actions, $this->passThroughCrypto());
        return $actions;
    }

    private function passThroughCrypto(): CryptoInterface
    {
        $crypto = $this->createStub(CryptoInterface::class);
        $crypto->method('encryptForFilesystem')->willReturnArgument(0);
        return $crypto;
    }

    private function deleteQueueRows(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM `oe_faxsms_queue` WHERE `account` = ?', [self::ACCOUNT]);
    }

    /**
     * @codeCoverageIgnore Only reached from setUpBeforeClass, which runs before coverage instrumentation starts.
     */
    private static function repoRoot(): string
    {
        return dirname(__DIR__, 5);
    }
}
