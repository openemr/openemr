<?php

/**
 * Isolated tests ensuring TeleHealthRemoteRegistrationService redacts
 * response bodies, credentials, and exception objects from error logs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2027 Altispeed Technologies <https://www.altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Modules\ComlinkTelehealth;

use Comlink\OpenEMR\Modules\TeleHealthModule\Models\TeleHealthUser;
use Comlink\OpenEMR\Modules\TeleHealthModule\Models\UserVideoRegistrationRequest;
use Comlink\OpenEMR\Modules\TeleHealthModule\Repository\TeleHealthUserRepository;
use Comlink\OpenEMR\Modules\TeleHealthModule\Services\TelehealthRegistrationCodeService;
use Comlink\OpenEMR\Modules\TeleHealthModule\Services\TeleHealthRemoteRegistrationService;
use Comlink\OpenEMR\Modules\TeleHealthModule\TelehealthGlobalConfig;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenEMR\Common\Database\SqlQueryException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Comlink\\OpenEMR\\Modules\\TeleHealthModule\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file = __DIR__ . '/../../../../../interface/modules/custom_modules/oe-module-comlink-telehealth/src/' . $relative . '.php';
    if (is_file($file)) {
        if (!defined('OPENEMR_GLOBALS_LOADED')) {
            define('OPENEMR_GLOBALS_LOADED', true);
        }
        require_once $file;
    }
});

class TeleHealthRemoteRegistrationServiceLoggingTest extends TestCase
{
    /**
     * @return array{service: TeleHealthRemoteRegistrationService, logs: \ArrayObject<int, array{level: string, message: string, context: array<mixed>}>}
     */
    private function createService(Client $client, TeleHealthUserRepository $repo): array
    {
        /** @var \ArrayObject<int, array{level: string, message: string, context: array<mixed>}> $logs */
        $logs = new \ArrayObject();
        $logger = new class ($logs) extends AbstractLogger {
            /** @param \ArrayObject<int, array{level: string, message: string, context: array<mixed>}> $logs */
            public function __construct(private readonly \ArrayObject $logs)
            {
            }

            /** @param array<mixed> $context */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs->append([
                    'level' => is_string($level) ? $level : '',
                    'message' => (string) $message,
                    'context' => $context,
                ]);
            }
        };

        $config = $this->createStub(TelehealthGlobalConfig::class);
        $config->method('getRegistrationAPIURI')->willReturn('https://telehealth.example.test/api/');
        $config->method('getRegistrationAPIUserId')->willReturn('SECRET_TK1_VALUE');
        $config->method('getRegistrationAPIPassword')->willReturn('SECRET_TK2_VALUE');
        $config->method('getRegistrationAPICmsId')->willReturn('SECRET_TK3_VALUE');
        $config->method('getInstitutionId')->willReturn('inst-1');
        $config->method('getInstitutionName')->willReturn('Clinic');

        $codeService = $this->createStub(TelehealthRegistrationCodeService::class);
        $service = new TeleHealthRemoteRegistrationService($config, $codeService, $logger, $repo);
        $service->setHttpClient($client);

        return ['service' => $service, 'logs' => $logs];
    }

    public function testProvisionFailureLogsMetadataWithoutResponseBody(): void
    {
        $client = $this->createStub(Client::class);
        $client->method('post')->willReturn(new Response(500, [], '{"ssn":"123-45-6789","secret":"leak"}'));

        $repo = $this->createStub(TeleHealthUserRepository::class);
        $repo->method('decryptPassword')->willReturn('plain-pass');

        ['service' => $service, 'logs' => $logs] = $this->createService($client, $repo);

        $req = (new UserVideoRegistrationRequest())
            ->setUsername('patient1')
            ->setPassword('enc-pass')
            ->setInstituationId('inst-1')->setRegistrationCode('reg-1')->setDbRecordId(42);

        $this->assertFalse($service->addNewUser($req));
        $this->assertCount(1, $logs);
        $entry = $logs[0];
        $this->assertSame(500, $entry['context']['status'] ?? null);
        $this->assertSame('userprovision', $entry['context']['endpoint'] ?? null);
        $this->assertArrayNotHasKey('response', $entry['context']);
        $serialized = json_encode($entry) ?: '';
        $this->assertStringNotContainsString('123-45-6789', $serialized);
    }

    public function testGuzzleExceptionLogsPathAndClassWithoutSecretsOrTrace(): void
    {
        $client = $this->createStub(Client::class);
        $client->method('post')->willThrowException(
            new RequestException(
                'Failed with SvcmgrTk1=SECRET_TK1_VALUE SvcmgrTk2=SECRET_TK2_VALUE',
                new Request('POST', 'https://telehealth.example.test/api/usersuspend?token=qs_secret')
            )
        );

        $repo = $this->createStub(TeleHealthUserRepository::class);
        $repo->method('getUser')->willReturn(new TeleHealthUser());
        $repo->method('decryptPassword')->willReturn('plain-pass');

        ['service' => $service, 'logs' => $logs] = $this->createService($client, $repo);

        $this->assertFalse($service->suspendUser('patient1', 'enc-pass'));
        $this->assertGreaterThanOrEqual(1, count($logs));
        $first = $logs[0];
        $this->assertSame('/api/usersuspend', $first['context']['endpointPath'] ?? null);
        $this->assertSame(RequestException::class, $first['context']['exceptionClass'] ?? null);
        $this->assertArrayNotHasKey('trace', $first['context']);
        $this->assertArrayNotHasKey('exception', $first['context']);
        $serialized = json_encode($logs->getArrayCopy()) ?: '';
        $this->assertStringNotContainsString('SECRET_TK1_VALUE', $serialized);
        $this->assertStringNotContainsString('SECRET_TK2_VALUE', $serialized);
        $this->assertStringNotContainsString('qs_secret', $serialized);
    }

    public function testSqlSaveFailureOmitsExceptionObjectAndUserRecord(): void
    {
        $client = $this->createStub(Client::class);
        $client->method('post')->willReturn(new Response(200, [], '{}'));

        $repo = $this->createStub(TeleHealthUserRepository::class);
        $repo->method('decryptPassword')->willReturn('plain-pass');
        $repo->method('saveUser')->willThrowException(new SqlQueryException('SELECT secret_auth_token FROM users'));

        ['service' => $service, 'logs' => $logs] = $this->createService($client, $repo);

        $req = (new UserVideoRegistrationRequest())
            ->setUsername('patient1')
            ->setPassword('SUPER_SECRET_AUTH_TOKEN')
            ->setInstituationId('inst-1')->setRegistrationCode('reg-1')->setDbRecordId(42);

        try {
            $service->addNewUser($req);
            $this->fail('Expected SqlQueryException to be rethrown');
        } catch (SqlQueryException) {
            // expected
        }

        $this->assertCount(1, $logs);
        $entry = $logs[0];
        $this->assertSame(SqlQueryException::class, $entry['context']['exceptionClass'] ?? null);
        $this->assertArrayNotHasKey('record', $entry['context']);
        $this->assertArrayNotHasKey('exception', $entry['context']);
        $serialized = json_encode($entry) ?: '';
        $this->assertStringNotContainsString('SUPER_SECRET_AUTH_TOKEN', $serialized);
    }
}
