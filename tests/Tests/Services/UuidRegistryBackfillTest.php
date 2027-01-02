<?php

/**
 * The uuid backfill gives rows that have none a uuid and leaves a uuid already set alone, even
 * when another request set it after the backfill picked the row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class UuidRegistryBackfillTest extends TestCase
{
    /** Company ids no real data uses; setUp() and tearDown() remove them. */
    private const MISSING = 990016801;
    private const FILLED = 990016802;

    protected function setUp(): void
    {
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException(
            "DELETE `r` FROM `uuid_registry` AS `r` JOIN `insurance_companies` AS `c` ON `c`.`uuid` = `r`.`uuid`"
            . " WHERE `c`.`id` IN (?, ?)",
            [self::MISSING, self::FILLED]
        );
        QueryUtils::sqlStatementThrowException(
            "DELETE FROM `insurance_companies` WHERE `id` IN (?, ?)",
            [self::MISSING, self::FILLED]
        );
    }

    private function addCompany(int $id, ?string $uuid): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO `insurance_companies` (`id`, `uuid`, `name`) VALUES (?, ?, 'uuid backfill test')",
            [$id, $uuid]
        );
    }

    private function uuidOf(int $id): mixed
    {
        return QueryUtils::fetchSingleValue("SELECT `uuid` FROM `insurance_companies` WHERE `id` = ?", 'uuid', [$id]);
    }

    private function registered(mixed $uuid): bool
    {
        return QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS `n` FROM `uuid_registry` WHERE `table_name` = 'insurance_companies' AND `uuid` = ?",
            'n',
            [$uuid]
        ) == 1;
    }

    private function registryRows(): int
    {
        $count = QueryUtils::fetchSingleValue(
            "SELECT COUNT(*) AS `n` FROM `uuid_registry` WHERE `table_name` = 'insurance_companies'",
            'n'
        );
        return is_numeric($count) ? (int) $count : -1;
    }

    #[Test]
    public function aRowWithNoUuidGetsOneAndItIsRegistered(): void
    {
        $this->addCompany(self::MISSING, null);

        UuidRegistry::createMissingUuidsForTables(['insurance_companies']);

        $uuid = $this->uuidOf(self::MISSING);
        self::assertIsString($uuid);
        self::assertSame(16, strlen($uuid));
        self::assertTrue($this->registered($uuid));
    }

    /**
     * The backfill picked both rows while both had no uuid; another request has since given
     * FILLED one. That uuid stays, and no registry row is left for a uuid nothing holds.
     */
    #[Test]
    public function aUuidSetAfterTheRowWasPickedIsKept(): void
    {
        $this->addCompany(self::MISSING, null);
        $theirs = (new UuidRegistry(['table_name' => 'insurance_companies']))->createUuid();
        $this->addCompany(self::FILLED, $theirs);
        $registry = new class (UuidRegistry::getUuidTableDefinitionForTable('insurance_companies')) extends UuidRegistry {
            /**
             * @param list<mixed> $ids
             */
            public function assign(array $ids): int
            {
                return $this->assignUuidsWhereMissing($ids);
            }
        };
        $before = $this->registryRows();

        $written = $registry->assign([self::MISSING, self::FILLED]);

        self::assertSame(1, $written);
        self::assertSame($theirs, $this->uuidOf(self::FILLED), 'the uuid already set is kept');
        $ours = $this->uuidOf(self::MISSING);
        self::assertIsString($ours);
        self::assertTrue($this->registered($ours));
        self::assertSame($before + 1, $this->registryRows(), 'one registry row, for the one uuid written');
    }

    /**
     * Inside the backfill's transaction its select reads a snapshot, so rows another request
     * filled keep coming back while the guarded update skips them. A pass that writes nothing
     * must end the loop.
     */
    #[Test]
    public function theBackfillStopsWhenAPassWritesNothing(): void
    {
        $this->addCompany(self::MISSING, null);
        $registry = new class (UuidRegistry::getUuidTableDefinitionForTable('insurance_companies')) extends UuidRegistry {
            public int $passes = 0;

            /**
             * Every row was given a uuid by another request after it was selected.
             *
             * @param list<mixed> $ids
             */
            protected function assignUuidsWhereMissing(array $ids): int
            {
                if (++$this->passes > 3) {
                    throw new \LogicException('the backfill did not stop');
                }
                return 0;
            }

            public function run(): int
            {
                return $this->createMissingUuids();
            }
        };

        self::assertSame(0, $registry->run());
        self::assertSame(1, $registry->passes);
    }

    /**
     * Services run the backfill each time they are built. With SELECT auditing on, a backfill
     * that finds nothing to do must not add patient-record entries to the audit log.
     */
    #[Test]
    public function aBackfillWithNothingToDoWritesNoAuditEntries(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $saved = [];
        foreach (['enable_auditlog', 'audit_events_query', 'audit_events_patient-record'] as $name) {
            $saved[$name] = $globals->get($name);
            $globals->set($name, '1');
        }
        self::resetAuditLogger();
        try {
            UuidRegistry::createMissingUuidsForTables(['patient_data', 'insurance_data']);
            EventAuditLogger::getInstance()->flushPendingQuerySummary();
            QueryUtils::clearSchemaCache();
            $before = self::lastLogId();

            UuidRegistry::createMissingUuidsForTables(['patient_data', 'insurance_data']);
            EventAuditLogger::getInstance()->flushPendingQuerySummary();

            self::assertSame($before, self::lastLogId(), 'the backfill wrote to the audit log');

            // The same settings do audit an ordinary read, so the check above can fail.
            QueryUtils::fetchRecords('SELECT `id` FROM `patient_data` LIMIT 1');
            EventAuditLogger::getInstance()->flushPendingQuerySummary();
            self::assertGreaterThan($before, self::lastLogId());
        } finally {
            foreach ($saved as $name => $value) {
                $globals->set($name, $value);
            }
            self::resetAuditLogger();
        }
    }

    private static function lastLogId(): int
    {
        $rows = QueryUtils::fetchRecordsNoLog('SELECT MAX(`id`) AS `id` FROM `log`');
        $id = $rows[0]['id'] ?? null;
        return is_numeric($id) ? (int) $id : 0;
    }

    /** The logger reads its settings when it is built. */
    private static function resetAuditLogger(): void
    {
        (new ReflectionProperty(EventAuditLogger::class, 'instances'))->setValue(null, []);
    }
}
