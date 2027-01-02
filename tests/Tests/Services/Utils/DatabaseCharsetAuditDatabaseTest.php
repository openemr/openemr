<?php

/**
 * Exercises the database character-set audit against a real legacy column.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Utils;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\Utils\DatabaseCharsetAudit;
use PHPUnit\Framework\TestCase;

final class DatabaseCharsetAuditDatabaseTest extends TestCase
{
    private string $tableName;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tableName = 'charset_audit_test_' . bin2hex(random_bytes(6));
        $createTableSql = str_replace(
            '__TABLE_NAME__',
            $this->quotedTableName(),
            <<<'MYSQL'
                CREATE TABLE __TABLE_NAME__ (
                    `id` int NOT NULL AUTO_INCREMENT,
                    `legacy_value` varchar(32) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
                    PRIMARY KEY (`id`)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4
                MYSQL
        );
        QueryUtils::sqlStatementThrowException($createTableSql);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->tableName)) {
                QueryUtils::sqlStatementThrowException(
                    'DROP TABLE IF EXISTS ' . $this->quotedTableName()
                );
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testReportsTableWithLegacyColumnCharacterSet(): void
    {
        $tablesByCharacterSet = (new DatabaseCharsetAudit())->getTablesWithLegacyCharacterSets();

        self::assertArrayHasKey('latin1', $tablesByCharacterSet);
        self::assertContains($this->tableName, $tablesByCharacterSet['latin1']);
    }

    private function quotedTableName(): string
    {
        return '`' . $this->tableName . '`';
    }
}
