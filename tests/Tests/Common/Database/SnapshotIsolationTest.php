<?php

/**
 * Database tests that every connection OpenEMR opens turns off MariaDB's
 * innodb_snapshot_isolation, and that a transaction which reads and then
 * allocates an id keeps its earlier writes when another connection allocates
 * in between.
 *
 * @see https://github.com/openemr/openemr/issues/15656
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Common\Database;

use Doctrine\DBAL\DriverManager;
use OpenEMR\BC\Database;
use OpenEMR\BC\DatabaseConnectionFactory;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class SnapshotIsolationTest extends TestCase
{
    // A temporary table belongs to this connection only, and creating or
    // dropping one doesn't commit an open transaction.
    private const TABLE = 'snapshot_isolation_test';

    private const VARIABLE_SQL = "SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'";

    protected function tearDown(): void
    {
        QueryUtils::sqlStatementThrowException('DROP TEMPORARY TABLE IF EXISTS `' . self::TABLE . '`', [], true);
    }

    public function testMainAdodbConnectionTurnsItOff(): void
    {
        $row = QueryUtils::querySingleRow(self::VARIABLE_SQL, [], false);
        $this->assertOffWhereSupported(is_array($row) ? $row : null);
    }

    public function testFactoryAdodbConnectionTurnsItOff(): void
    {
        // @phpstan-ignore staticMethod.deprecatedClass (testing the deprecated factory itself)
        $conn = DatabaseConnectionFactory::createAdodb(self::options());
        try {
            $row = $conn->GetRow(self::VARIABLE_SQL);
            $this->assertOffWhereSupported(is_array($row) && $row !== [] ? $row : null);
        } finally {
            $conn->Close();
        }
    }

    public function testFactoryMysqliConnectionTurnsItOff(): void
    {
        // @phpstan-ignore staticMethod.deprecatedClass (testing the deprecated factory itself)
        $mysqli = DatabaseConnectionFactory::createMysqli(self::options(), persistent: false);
        try {
            $result = $mysqli->query(self::VARIABLE_SQL);
            $this->assertInstanceOf(\mysqli_result::class, $result);
            $row = $result->fetch_assoc();
            $this->assertOffWhereSupported(is_array($row) ? $row : null);
        } finally {
            $mysqli->close();
        }
    }

    public function testFactoryDbalConnectionTurnsItOff(): void
    {
        // @phpstan-ignore staticMethod.deprecatedClass (testing the deprecated factory itself)
        $conn = DatabaseConnectionFactory::createDbal(self::options(), persistent: false);
        try {
            $row = $conn->fetchAssociative(self::VARIABLE_SQL);
            $this->assertOffWhereSupported($row === false ? null : $row);
        } finally {
            $conn->close();
        }
    }

    public function testDatabaseSingletonConnectionTurnsItOff(): void
    {
        $this->assertOffWhereSupported(Database::instance()->fetchOneRow(self::VARIABLE_SQL, []));
    }

    public function testDbalConnectionBuiltFromTheParamsTurnsItOff(): void
    {
        // The service container builds its DBAL connections this way, without
        // the factory (config/database.php).
        $conn = DriverManager::getConnection(self::options()->toDbalParams());
        try {
            $row = $conn->fetchAssociative(self::VARIABLE_SQL);
            $this->assertOffWhereSupported($row === false ? null : $row);
        } finally {
            $conn->close();
        }
    }

    public function testTransactionKeepsItsWritesWhenAnotherConnectionAllocatesAnIdAfterItsFirstRead(): void
    {
        QueryUtils::sqlStatementThrowException(
            'CREATE TEMPORARY TABLE `' . self::TABLE . '` (`value` VARCHAR(20) NOT NULL) ENGINE=InnoDB',
            [],
            true,
        );
        $other = DriverManager::getConnection(self::options()->toDbalParams());
        try {
            [$otherId, $id] = QueryUtils::inTransaction(function () use ($other): array {
                // The first plain read gives the transaction its read view.
                QueryUtils::fetchSingleValue('SELECT COUNT(*) AS `count` FROM `users`', 'count');
                $this->insert('before');

                // Another connection allocates, so the sequences row changes
                // after the read view was taken.
                $other->executeStatement('UPDATE `sequences` SET `id` = LAST_INSERT_ID(`id` + 1)');
                $otherId = $other->fetchOne('SELECT LAST_INSERT_ID()');

                // With snapshot isolation on, this UPDATE fails with ERROR 1020
                // and the server rolls back the whole transaction. ADODB's
                // GenID() then retries and returns an id anyway, so the only
                // sign of the failure is that the 'before' row is gone.
                $id = QueryUtils::generateId();
                $this->insert('after');
                return [$otherId, $id];
            });
        } finally {
            $other->close();
        }

        $this->assertIsNumeric($otherId);
        $this->assertGreaterThan((int) $otherId, $id);
        $this->assertSame(['before', 'after'], $this->values());
    }

    private static function options(): DatabaseConnectionOptions
    {
        return DatabaseConnectionOptions::forSite(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'));
    }

    /**
     * @param array<array-key, mixed>|null $row the SHOW VARIABLES row, or null when the
     *                                          server has no such variable (MySQL, MariaDB before 10.6.18)
     */
    private function assertOffWhereSupported(?array $row): void
    {
        if ($row === null) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->assertSame('OFF', $row['Value'] ?? $row['VALUE'] ?? null);
    }

    private function insert(string $value): void
    {
        QueryUtils::sqlInsert('INSERT INTO `' . self::TABLE . '` (`value`) VALUES (?)', [$value]);
    }

    /**
     * @return list<string>
     */
    private function values(): array
    {
        $values = [];
        foreach (QueryUtils::fetchRecords('SELECT `value` FROM `' . self::TABLE . '`', [], true) as $row) {
            $value = $row['value'];
            $this->assertIsString($value);
            $values[] = $value;
        }
        return $values;
    }
}
