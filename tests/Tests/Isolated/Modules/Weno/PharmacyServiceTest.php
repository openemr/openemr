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

    use OpenEMR\Common\Database\SqlQueryException;
    use OpenEMR\Core\OEGlobalsBag;
    use OpenEMR\Modules\WenoModule\Services\PharmacyService;
    use PHPUnit\Framework\Attributes\Group;
    use PHPUnit\Framework\Attributes\Test;
    use PHPUnit\Framework\TestCase;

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
            $bag->set('last_mysql_error', 'Table is read only');
            $bag->set('lastidado', 1);
        }

        protected function tearDown(): void
        {
            $bag = OEGlobalsBag::getInstance();
            $bag->set('adodb', $this->previousAdodb);
            $bag->set('last_mysql_error', $this->previousLastError);
            $bag->set('lastidado', $this->previousLastId);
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
        public function noPrimaryPharmacyWritesNothingForANewPatient(): void
        {
            $connection = $this->connect(existingRow: false, writesSucceed: true);

            (new PharmacyService())->updatePatientWenoPharmacy(5, ['primary_pharmacy' => ''] + self::CHOICE);

            self::assertSame([], $connection->writes);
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
