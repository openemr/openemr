<?php

/**
 * A patient's Weno pharmacy choice that cannot be saved is reported to the caller.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace {
    // OpenEMR registers the module's namespace at runtime, so this suite has to do it.
    spl_autoload_register(static function (string $class): void {
        $prefix = 'OpenEMR\\Modules\\WenoModule\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $file = dirname(__DIR__, 5) . '/interface/modules/custom_modules/oe-module-weno/src/'
            . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

namespace OpenEMR\Tests\Isolated\Modules\Weno {

    use OpenEMR\BC\ServiceContainer;
    use OpenEMR\Common\Crypto\CryptoInterface;
    use OpenEMR\Common\Database\SqlQueryException;
    use OpenEMR\Common\Http\RequestTerminator;
    use OpenEMR\Common\Session\SessionWrapperFactory;
    use OpenEMR\Core\OEGlobalsBag;
    use OpenEMR\Events\Patient\PatientBeforeCreatedAuxEvent;
    use OpenEMR\Events\Patient\PatientUpdatedEventAux;
    use OpenEMR\Modules\WenoModule\Bootstrap;
    use OpenEMR\Modules\WenoModule\Services\PharmacyService;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\Attributes\Test;
    use PHPUnit\Framework\TestCase;
    use Psr\Log\LoggerInterface;
    use ReflectionClass;
    use RuntimeException;
    use Symfony\Component\EventDispatcher\EventDispatcher;
    use Symfony\Component\HttpFoundation\Session\Session;
    use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

    #[Group('isolated')]
    #[Group('weno')]
    final class PharmacyServiceTest extends TestCase
    {
        private const CHOICE = [
            'primary_pharmacy' => '1234567',
            'alternate_pharmacy' => '7654321',
            'search_persist' => '{}',
        ];

        private mixed $previousAdodb;

        private mixed $previousLastError;

        private mixed $previousLastId;

        private bool $previousDisableTranslation;

        public static function setUpBeforeClass(): void
        {
            // QueryUtils loads sql.inc.php on first use; keep it from connecting.
            if (!defined('OPENEMR_STATIC_ANALYSIS')) {
                require_once dirname(__DIR__, 5) . '/rector-bootstrap.php';
            }
        }

        protected function setUp(): void
        {
            $bag = OEGlobalsBag::getInstance();
            $this->previousAdodb = $bag->get('adodb');
            $this->previousLastError = $bag->get('last_mysql_error');
            $this->previousLastId = $bag->get('lastidado');
            $this->previousDisableTranslation = $bag->getBoolean('disable_translation');
            $bag->set('last_mysql_error', 'Table is read only');
            $bag->set('disable_translation', true);
            $bag->set('lastidado', 1);
        }

        protected function tearDown(): void
        {
            $bag = OEGlobalsBag::getInstance();
            $bag->set('adodb', $this->previousAdodb);
            $bag->set('last_mysql_error', $this->previousLastError);
            $bag->set('lastidado', $this->previousLastId);
            $bag->set('disable_translation', $this->previousDisableTranslation);
        }

        #[Test]
        public function aFailedFirstSaveIsReported(): void
        {
            $this->connect(existingRow: false, writesSucceed: false);

            $this->expectException(SqlQueryException::class);
            (new PharmacyService())->updatePatientWenoPharmacy(5, self::CHOICE);
        }

        #[Test]
        public function aFailedChangeIsReported(): void
        {
            $this->connect(existingRow: true, writesSucceed: false);

            $this->expectException(SqlQueryException::class);
            (new PharmacyService())->updatePatientWenoPharmacy(5, self::CHOICE);
        }

        #[Test]
        public function aFirstChoiceIsInserted(): void
        {
            $connection = $this->connect(existingRow: false, writesSucceed: true);

            (new PharmacyService())->updatePatientWenoPharmacy(5, self::CHOICE);

            self::assertCount(1, $connection->writes);
            self::assertStringStartsWith('INSERT INTO weno_assigned_pharmacy', $connection->writes[0][0]);
            self::assertSame([5, '1234567', '7654321', '{}'], $connection->writes[0][1]);
        }

        #[Test]
        public function aLaterChoiceUpdatesTheExistingRow(): void
        {
            $connection = $this->connect(existingRow: true, writesSucceed: true);

            (new PharmacyService())->updatePatientWenoPharmacy(5, self::CHOICE);

            self::assertCount(1, $connection->writes);
            self::assertStringStartsWith('UPDATE weno_assigned_pharmacy', $connection->writes[0][0]);
            self::assertSame(['1234567', '7654321', '{}', 5], $connection->writes[0][1]);
        }

        #[Test]
        public function noPharmacyWritesNothingForANewPatient(): void
        {
            $connection = $this->connect(existingRow: false, writesSucceed: true);

            (new PharmacyService())->updatePatientWenoPharmacy(
                5,
                ['primary_pharmacy' => '', 'alternate_pharmacy' => ''] + self::CHOICE
            );

            self::assertSame([], $connection->writes);
        }

        #[Test]
        public function anAlternatePharmacyIsStoredWithoutAPrimary(): void
        {
            $connection = $this->connect(existingRow: false, writesSucceed: true);

            (new PharmacyService())->updatePatientWenoPharmacy(5, ['primary_pharmacy' => ''] + self::CHOICE);

            self::assertCount(1, $connection->writes);
            self::assertSame([5, '', '7654321', '{}'], $connection->writes[0][1]);
        }

        #[Test]
        public function aFailedSaveOnTheDemographicsFormEndsTheRequest(): void
        {
            $bootstrap = $this->bootstrapThatMustReportAFailure();
            $this->connect(existingRow: true, writesSucceed: false);

            $this->expectOutputRegex('/^The pharmacy selection was not saved/');
            $this->expectExceptionObject(new RuntimeException('request ended', 500));
            $bootstrap->updatePatientWenoPharmacies(new PatientUpdatedEventAux(5, self::CHOICE + ['weno_coverage' => 'Local']));
        }

        #[Test]
        public function aFailedSaveForANewPatientSaysThePatientExists(): void
        {
            $bootstrap = $this->bootstrapThatMustReportAFailure();
            $this->connect(existingRow: false, writesSucceed: false);
            $priorPost = $_POST;
            $_POST = self::CHOICE;

            $this->expectOutputRegex('/^The patient was created/');
            $this->expectExceptionObject(new RuntimeException('request ended', 500));
            try {
                $bootstrap->persistPatientWenoPharmacies(new PatientBeforeCreatedAuxEvent(5, ['weno_coverage' => 'Local']));
            } finally {
                $_POST = $priorPost;
            }
        }

        private function bootstrapThatMustReportAFailure(): Bootstrap
        {
            $logger = $this->createMock(LoggerInterface::class);
            $logger->expects(self::once())->method('error');
            $terminator = new RequestTerminator(static function (int $statusCode): never {
                throw new RuntimeException('request ended', $statusCode);
            });
            return $this->bootstrap($logger, $terminator);
        }

        /** Builds the module bootstrap with nobody signed in, so it queries nothing. */
        private function bootstrap(LoggerInterface $logger, RequestTerminator $terminator): Bootstrap
        {
            $factory = SessionWrapperFactory::getInstance();
            $reflection = new ReflectionClass(SessionWrapperFactory::class);
            $priorSession = $factory->isSessionActive() ? $factory->getActiveSession() : null;
            $priorStorage = $priorSession === null ? null : $factory->getActiveStorage();
            $storage = new MockArraySessionStorage();
            $factory->setActiveSession(new Session($storage), $storage);
            ServiceContainer::override(CryptoInterface::class, self::createStub(CryptoInterface::class));
            try {
                return new Bootstrap(new EventDispatcher(), $logger, $terminator);
            } finally {
                ServiceContainer::reset();
                $reflection->getProperty('activeSession')->setValue($factory, $priorSession);
                $reflection->getProperty('activeStorage')->setValue($factory, $priorStorage);
            }
        }

        private function connect(bool $existingRow, bool $writesSucceed): FakePharmacyConnection
        {
            $connection = new FakePharmacyConnection($existingRow, $writesSucceed);
            OEGlobalsBag::getInstance()->set('adodb', ['db' => $connection]);
            return $connection;
        }
    }

    /**
     * Stands in for the ADOdb connection: reads always work, writes work only when told to.
     */
    final class FakePharmacyConnection
    {
        /** @var list<array{string, mixed}> */
        public array $writes = [];

        public function __construct(private readonly bool $existingRow, private readonly bool $writesSucceed)
        {
        }

        public function Execute(string $sql, mixed $inputarr = false, bool $insertNeedReturn = false): FakePharmacyRows|false
        {
            if (str_starts_with($sql, 'SELECT')) {
                return new FakePharmacyRows($this->existingRow ? ['pid' => 5] : false);
            }
            $this->writes[] = [$sql, $inputarr];
            return $this->writesSucceed ? new FakePharmacyRows(false) : false;
        }
    }

    final readonly class FakePharmacyRows
    {
        public bool $EOF;

        /**
         * @param array<string, int>|false $row
         */
        public function __construct(private array|false $row)
        {
            $this->EOF = $row === false;
        }

        /**
         * @return array<string, int>|false
         */
        public function FetchRow(): array|false
        {
            return $this->row;
        }
    }
}
